<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GenerateAssignmentRequest;
use App\Models\Assignment;
use App\Models\KantorPerwakilan;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Services\WhatsappReminderService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AssignmentController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('generateAssignment');

        $kantorPerwakilan = KantorPerwakilan::orderBy('nama')->get();
        $selectedKantorPerwakilan = $request->filled('kantor_perwakilan_id')
            ? $kantorPerwakilan->firstWhere('id', $request->integer('kantor_perwakilan_id'))
            : null;
        $officers = collect();
        $batch = session('assignment_batch');

        if ($selectedKantorPerwakilan) {
            $regionIds = $selectedKantorPerwakilan->regions()->pluck('regions.id')->all();
            $officers = Officer::query()
                ->where('is_active', true)
                ->where(function ($query) use ($selectedKantorPerwakilan, $regionIds) {
                    $query->where('kantor_perwakilan_id', $selectedKantorPerwakilan->id);
                    if ($regionIds !== []) {
                        $query->orWhereIn('region_id', $regionIds);
                    }
                })
                ->orderBy('name')
                ->get();
        }

        $batchPas = collect();
        if ($batch && $selectedKantorPerwakilan && (int) $batch['kantor_perwakilan_id'] === $selectedKantorPerwakilan->id) {
            $batchPas = PaOrder::with('region')
                ->whereIn('id', $batch['pa_ids'])
                ->orderBy('pa_number')
                ->get();
        }

        // Daftar PA yang belum ditugaskan di KP ini, bisa dicari dan
        // dicentang untuk ditambahkan ke batch. PA yang sudah masuk
        // batch tidak tampil lagi di daftar ini.
        $unassignedPas = collect();
        $unassignedTotal = 0;
        $search = trim((string) $request->string('q'));
        $sort = $request->string('sort')->toString();
        if (! in_array($sort, ['tertua', 'rute'], true)) {
            $sort = 'tertua';
        }
        if ($selectedKantorPerwakilan) {
            $regionIds = $selectedKantorPerwakilan->regions()->pluck('regions.id')->all();
            $unassignedQuery = PaOrder::with('region')
                ->where('current_status', PaOrder::STATUS_UNASSIGNED)
                ->where(function ($query) use ($selectedKantorPerwakilan, $regionIds) {
                    $query->where('kantor_perwakilan_id', $selectedKantorPerwakilan->id);
                    if ($regionIds !== []) {
                        $query->orWhereIn('region_id', $regionIds);
                    }
                });

            if ($batch && (int) ($batch['kantor_perwakilan_id'] ?? 0) === $selectedKantorPerwakilan->id && ! empty($batch['pa_ids'])) {
                $unassignedQuery->whereNotIn('id', $batch['pa_ids']);
            }

            if ($search !== '') {
                $unassignedQuery->where(function ($query) use ($search) {
                    $query->where('pa_number', 'like', "%{$search}%")
                        ->orWhere('customer_id', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%");
                });
            }

            $unassignedTotal = (clone $unassignedQuery)->count();
            $unassignedPas = $unassignedQuery->orderBy('pa_date')->orderBy('pa_number')->limit(100)->get();

            // Urutan Rute terdekat: greedy nearest-neighbor. Berangkat
            // dari kantor KP, lalu tiap PA berikutnya adalah PA yang
            // paling dekat dengan PA sebelumnya, supaya petugas
            // mengunjungi alamat yang berdekatan secara berurutan dan
            // tidak bolak-balik. PA tanpa koordinat ditaruh paling
            // akhir. Kalau KP tidak punya koordinat, urutan tetap
            // seperti semula (pa_date). Koordinat PA diisi dari
            // halaman detail PA.
            if ($sort === 'rute') {
                $kpLatitude = $selectedKantorPerwakilan->latitude;
                $kpLongitude = $selectedKantorPerwakilan->longitude;
                if (is_numeric($kpLatitude) && is_numeric($kpLongitude)) {
                    $denganKoordinat = $unassignedPas->filter(fn ($pa) => is_numeric($pa->latitude) && is_numeric($pa->longitude));
                    $tanpaKoordinat = $unassignedPas->reject(fn ($pa) => is_numeric($pa->latitude) && is_numeric($pa->longitude));
                    $rute = collect();
                    $latSaatIni = (float) $kpLatitude;
                    $lngSaatIni = (float) $kpLongitude;
                    $sisa = $denganKoordinat->values();
                    while ($sisa->isNotEmpty()) {
                        $terdekat = $sisa->sortBy(fn ($pa) => $this->haversineKm($latSaatIni, $lngSaatIni, $pa->latitude, $pa->longitude))->first();
                        $terdekat->jarak_km = $this->haversineKm($latSaatIni, $lngSaatIni, $terdekat->latitude, $terdekat->longitude);
                        $terdekat->jarak_dari_kp = $rute->isEmpty();
                        $latSaatIni = (float) $terdekat->latitude;
                        $lngSaatIni = (float) $terdekat->longitude;
                        $rute->push($terdekat);
                        $sisa = $sisa->reject(fn ($pa) => $pa->id === $terdekat->id)->values();
                    }
                    foreach ($tanpaKoordinat as $pa) {
                        $pa->jarak_km = null;
                    }
                    $unassignedPas = $rute->concat($tanpaKoordinat)->values();
                }
            }
        }

        return view('admin.assignment.index', compact(
            'kantorPerwakilan', 'selectedKantorPerwakilan', 'officers', 'batch', 'batchPas',
            'unassignedPas', 'unassignedTotal', 'search', 'sort'
        ));
    }

    /**
     * Jarak haversine (km) antara dua titik lat/lng. Null kalau salah
     * satu koordinat tidak tersedia.
     */
    private function haversineKm(mixed $lat1, mixed $lng1, mixed $lat2, mixed $lng2): ?float
    {
        if (! is_numeric($lat1) || ! is_numeric($lng1) || ! is_numeric($lat2) || ! is_numeric($lng2)) {
            return null;
        }

        $earthRadiusKm = 6371;
        $dLat = deg2rad((float) $lat2 - (float) $lat1);
        $dLng = deg2rad((float) $lng2 - (float) $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad((float) $lat1)) * cos(deg2rad((float) $lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earthRadiusKm * asin(min(1, sqrt($a)));
    }
    /**
     * Template Excel batch PA (kolom pertama wajib: NO PA).
     * Admin tinggal isi, lalu upload di halaman Auto-Assignment.
     */
    public function template()
    {
        $this->authorize('generateAssignment');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Batch PA');
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'CATATAN']], null, 'A1');
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (['A', 'B', 'C'] as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $petunjuk = $spreadsheet->createSheet();
        $petunjuk->setTitle('Petunjuk');
        $petunjuk->fromArray([
            ['Cara pakai template ini'],
            ['1. Isi kolom NO PA dengan nomor PA yang mau dibagikan ke petugas.'],
            ['2. Kolom ID PELANGGAN dan CATATAN boleh dikosongkan.'],
            ['3. Satu baris = satu PA.'],
            ['4. Upload file ini di halaman Auto-Assignment, pilih KP, lalu pilih petugas.'],
            ['5. Hanya PA berstatus UNASSIGNED di KP yang dipilih yang bisa dibagikan.'],
            ['6. PA yang belum ada di Master Data PA akan dibuat baru (status UNASSIGNED, wilayah kosong) dan langsung masuk Master PA.'],
            ['7. PA yang sudah ditugaskan atau di luar KP akan dilewati dan dilaporkan.'],
        ], null, 'A1');
        $petunjuk->getColumnDimension('A')->setAutoSize(true);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-batch-pa.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Langkah 1 alur baru: upload file Excel batch PA + pilih KP.
     * File dibaca, nomor PA dicocokkan ke Master Data PA; PA yang
     * belum ada dibuat baru (UNASSIGNED, KP terpilih, wilayah kosong)
     * supaya langsung masuk Master PA. Hasilnya disimpan di session
     * untuk langkah generate.
     */
    public function batchPreview(Request $request)
    {
        $this->authorize('generateAssignment');

        $data = $request->validate([
            'kantor_perwakilan_id' => ['required', 'exists:kantor_perwakilan,id'],
            'pa_file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:2048'],
        ]);

        $office = KantorPerwakilan::findOrFail($data['kantor_perwakilan_id']);

        try {
            $batchRows = $this->readBatchRowsFromFile($request->file('pa_file'));
        } catch (\Throwable) {
            return back()->withErrors([
                'pa_file' => 'File tidak bisa dibaca sebagai Excel/CSV. Pakai template Excel yang sudah disediakan.',
            ]);
        }

        if ($batchRows === []) {
            return back()->withErrors([
                'pa_file' => 'File tidak berisi nomor PA. Pakai template Excel (kolom pertama: NO PA).',
            ]);
        }

        $regionIds = $office->regions()->pluck('regions.id')->all();
        $lookupNumbers = array_values(array_unique(array_merge(
            array_column($batchRows, 'pa_number'),
            array_map(fn ($number) => mb_strtoupper($number), array_column($batchRows, 'pa_number'))
        )));
        $orders = PaOrder::with('region')
            ->whereIn('pa_number', $lookupNumbers)
            ->get()
            ->keyBy(fn (PaOrder $pa) => mb_strtoupper(trim($pa->pa_number)));

        $paIds = [];
        $skipped = [];
        $createdCount = 0;
        $seen = [];
        foreach ($batchRows as $row) {
            $number = $row['pa_number'];
            $key = mb_strtoupper(trim($number));

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $pa = $orders->get($key);

            if (! $pa) {
                // PA belum ada di Master Data PA: buat baru supaya
                // langsung masuk Master PA (UNASSIGNED, KP terpilih,
                // wilayah kosong — bisa dilengkapi di Master PA).
                $pa = PaOrder::firstOrCreate(
                    ['pa_number' => $number],
                    [
                        'customer_id' => $row['customer_id'],
                        'customer_name' => $row['customer_id'] ?: $number,
                        'notes' => $row['notes'],
                        'kantor_perwakilan_id' => $office->id,
                        'region_id' => null,
                        'pa_date' => now()->toDateString(),
                        'current_status' => PaOrder::STATUS_UNASSIGNED,
                    ]
                );

                if ($pa->wasRecentlyCreated) {
                    $createdCount++;
                }
            }

            $inScope = (int) $pa->kantor_perwakilan_id === $office->id
                || in_array($pa->region_id, $regionIds, true);

            if (! $inScope) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Di luar wilayah ' . $office->nama];
                continue;
            }

            if ($pa->current_status !== PaOrder::STATUS_UNASSIGNED) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Sudah ' . $pa->current_status];
                continue;
            }

            $paIds[] = $pa->id;
        }

        session(['assignment_batch' => [
            'kantor_perwakilan_id' => $office->id,
            'pa_ids' => $paIds,
            'skipped' => $skipped,
            'created_count' => $createdCount,
        ]]);

        $status = count($paIds) . ' PA siap dibagikan';
        if ($createdCount > 0) {
            $status .= ' (' . $createdCount . ' baru masuk Master PA)';
        }
        $status .= ', ' . count($skipped) . ' dilewati. Pilih petugas lalu Generate Tugas.';

        return redirect()
            ->route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id])
            ->with('status', $status);
    }

    /**
     * Tambah PA dari daftar unassigned ke batch: admin pilih KP dulu,
     * cari PA-nya, centang, lalu PA itu masuk ke batch dan siap
     * dibagikan saat Generate Tugas. Hanya PA UNASSIGNED di KP yang
     * dipilih yang bisa ditambahkan; tanpa upload file pun bisa.
     */
    public function addToBatch(Request $request)
    {
        $this->authorize('generateAssignment');

        $data = $request->validate([
            'kantor_perwakilan_id' => ['required', 'exists:kantor_perwakilan,id'],
            'pa_ids' => ['required', 'array', 'min:1'],
            'pa_ids.*' => ['required', 'integer', 'exists:pa_orders,id'],
        ]);

        $office = KantorPerwakilan::findOrFail($data['kantor_perwakilan_id']);
        $regionIds = $office->regions()->pluck('regions.id')->all();
        $batch = session('assignment_batch');

        // Batch yang masih aktif untuk KP lain diganti dengan batch KP ini.
        $replaced = $batch && (int) ($batch['kantor_perwakilan_id'] ?? 0) !== $office->id;
        $paIds = $replaced ? [] : (array) ($batch['pa_ids'] ?? []);
        $skipped = $replaced ? [] : (array) ($batch['skipped'] ?? []);

        $added = 0;
        $notAdded = 0;
        foreach ($data['pa_ids'] as $paId) {
            if (in_array($paId, $paIds, true)) {
                continue;
            }

            $pa = PaOrder::find($paId);
            $inScope = $pa && ((int) $pa->kantor_perwakilan_id === $office->id
                || in_array($pa->region_id, $regionIds, true));

            if (! $pa || $pa->current_status !== PaOrder::STATUS_UNASSIGNED || ! $inScope) {
                $notAdded++;
                continue;
            }

            $paIds[] = $pa->id;
            $added++;
        }

        session(['assignment_batch' => [
            'kantor_perwakilan_id' => $office->id,
            'pa_ids' => $paIds,
            'skipped' => $skipped,
            'created_count' => $replaced ? 0 : (int) ($batch['created_count'] ?? 0),
        ]]);

        $message = $added . ' PA ditambahkan ke batch.';
        if ($replaced) {
            $message .= ' Batch KP sebelumnya diganti.';
        }
        if ($notAdded > 0) {
            $message .= ' ' . $notAdded . ' PA dilewati (sudah tidak UNASSIGNED atau di luar ' . $office->nama . ').';
        }

        return redirect()
            ->route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id])
            ->with('status', $message);
    }
    /**
     * Langkah 2 alur baru: bagikan PA dari file batch ke petugas
     * yang dipilih, round-robin tanpa batas kuota — semua PA di
     * batch dibagi rata ke petugas yang dicentang.
     */
    public function generate(GenerateAssignmentRequest $request)
    {
        $data = $request->validated();
        $office = KantorPerwakilan::findOrFail($data['kantor_perwakilan_id']);
        $batch = session('assignment_batch');

        if (! $batch || (int) ($batch['kantor_perwakilan_id'] ?? 0) !== $office->id || empty($batch['pa_ids'])) {
            return back()->withErrors([
                'pa_file' => 'Batch PA belum di-upload atau sudah kedaluwarsa. Upload ulang file Excel batch-nya.',
            ]);
        }

        $regionIds = $office->regions()->pluck('regions.id')->all();
        $officers = Officer::query()
            ->whereIn('id', $data['officer_ids'])
            ->where('is_active', true)
            ->where(function ($query) use ($office, $regionIds) {
                $query->where('kantor_perwakilan_id', $office->id);
                if ($regionIds !== []) {
                    $query->orWhereIn('region_id', $regionIds);
                }
            })
            ->orderBy('name')
            ->get();

        if ($officers->isEmpty()) {
            return back()->withErrors([
                'officer_ids' => 'Tidak ada petugas aktif yang dipilih di ' . $office->nama . '.',
            ]);
        }

        $result = DB::transaction(fn () => $this->runBatchGenerate($officers, $batch['pa_ids']));
        session()->forget('assignment_batch');

        $message = "{$result['assigned']} PA berhasil dibagikan ke {$result['officers_count']} petugas di {$office->nama}.";

        if ($result['skipped'] > 0) {
            $message .= " {$result['skipped']} PA dilewati (sudah tidak UNASSIGNED saat diproses).";
        }

        return back()->with('status', $message);
    }

    private function runBatchGenerate(Collection $officers, array $paIds): array
    {
        $candidates = PaOrder::query()
            ->whereIn('id', $paIds)
            ->where('current_status', PaOrder::STATUS_UNASSIGNED)
            ->orderBy('pa_number')
            ->get();

        $totalAssigned = 0;
        $officerIds = $officers->pluck('id')->values();
        $officerIndex = 0;

        foreach ($candidates as $pa) {
            $officerId = $officerIds[$officerIndex % $officerIds->count()];
            $officerIndex++;
            $this->assignOnePa($pa, $officerId);
            $totalAssigned++;
        }

        return [
            'assigned' => $totalAssigned,
            'officers_count' => $officers->count(),
            'skipped' => count($paIds) - $totalAssigned,
        ];
    }

    /**
     * Baca file batch jadi baris [pa_number, customer_id, notes].
     * Kolom A = NO PA (wajib), B = ID PELANGGAN, C = CATATAN.
     */
    private function readBatchRowsFromFile(UploadedFile $file): array
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        $batchRows = [];
        foreach ($rows as $row) {
            $number = trim((string) ($row[0] ?? ''));

            if ($number === '') {
                continue;
            }

            $lower = mb_strtolower($number);

            if (in_array($lower, ['no pa', 'no. pa', 'pa_number', 'pa number'], true)) {
                continue;
            }

            $customerId = trim((string) ($row[1] ?? ''));
            $notes = trim((string) ($row[2] ?? ''));

            $batchRows[] = [
                'pa_number' => $number,
                'customer_id' => $customerId !== '' ? $customerId : null,
                'notes' => $notes !== '' ? $notes : null,
            ];
        }

        return $batchRows;
    }

    private function assignOnePa(PaOrder $pa, int $officerId): void
    {
        // Simpan ke assignments, ubah status, catat status_logs
        $pa->update([
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officerId,
            'assigned_date' => now()->toDateString(),
        ]);

        Assignment::create([
            'pa_id' => $pa->id,
            'officer_id' => $officerId,
            'assign_date' => now()->toDateString(),
            'assigned_by' => auth()->id(),
            'source' => 'manual',
        ]);

        $pa->statusLogs()->create([
            'from_status' => PaOrder::STATUS_UNASSIGNED,
            'to_status' => PaOrder::STATUS_ASSIGNED,
            'changed_by' => auth()->id(),
            'changed_at' => now(),
        ]);

        $officer = Officer::with('region')->find($officerId);
        if ($officer) {
            $message = app(WhatsappReminderService::class)->buildDefaultMessage(
                $officer,
                $officer->region?->kabupaten_kota,
                max(1, (int) ($officer->daily_target ?? 20))
            );

            app(WhatsappReminderService::class)->send(
                $officer,
                $message,
                $officer->region?->kabupaten_kota,
                max(1, (int) ($officer->daily_target ?? 20))
            );
        }
    }

    /**
     * FR-06: ubah assignment manual (pindah petugas / lepas dari petugas).
     */
    public function remind(Request $request, Officer $officer, WhatsappReminderService $whatsappReminderService)
    {
        $this->authorize('generateAssignment');

        $office = $request->filled('kantor_perwakilan_id')
            ? KantorPerwakilan::find($request->integer('kantor_perwakilan_id'))
            : $officer->kantorPerwakilan;
        $region = $request->filled('region_id')
            ? Region::findOrFail($request->integer('region_id'))
            : $officer->region;

        $target = max(0, (int) $request->input('target_per_officer', $officer->daily_target ?? 20));
        $areaName = $office?->nama ?? $region?->kabupaten_kota;
        $message = $whatsappReminderService->buildDefaultMessage($officer, $areaName, $target);
        $waUrl = $whatsappReminderService->send($officer, $message, $areaName, $target);

        if ($waUrl) {
            return redirect()->back()->with('status', 'Reminder WhatsApp dikirim ke ' . $officer->name . '.');
        }

        return redirect()->back()->with('error', 'Nomor WhatsApp petugas belum tersedia untuk dikirim reminder.');
    }

    public function reassign(Request $request, Assignment $assignment)
    {
        $this->authorize('update', $assignment);

        $data = $request->validate([
            'officer_id' => ['nullable', 'exists:officers,id'],
        ]);

        $oldOfficerId = $assignment->officer_id;
        $paOrder = $assignment->paOrder;

        if (blank($data['officer_id']) && $paOrder->current_status !== PaOrder::STATUS_ASSIGNED) {
            return back()->withErrors([
                'assignment' => 'Hanya tugas yang belum dimulai yang dapat ditarik kembali.',
            ]);
        }

        if (blank($data['officer_id'])) {
            $paOrder->update([
                'current_officer_id' => null,
                'current_status' => PaOrder::STATUS_UNASSIGNED,
                'assigned_date' => null,
            ]);
            $assignment->update(['released_at' => now()]);
            $paOrder->statusLogs()->create([
                'from_status' => PaOrder::STATUS_ASSIGNED,
                'to_status' => PaOrder::STATUS_UNASSIGNED,
                'changed_by' => auth()->id(),
                'note' => 'Assignment ditarik kembali oleh Admin.',
                'changed_at' => now(),
            ]);
        } else {
            $paOrder->update(['current_officer_id' => $data['officer_id']]);
            $assignment->update(['officer_id' => $data['officer_id']]);
        }

        // FR-06 wajib tercatat -- reassignment tidak mengubah current_status
        // jadi PaOrderObserver TIDAK otomatis menangkap perubahan ini.
        \App\Services\AuditLogger::log(
            action: 'reassign_manual',
            entity: 'PaOrder',
            entityId: $paOrder->id,
            detail: "Petugas #{$oldOfficerId} \u2192 #".($data['officer_id'] ?? 'NULL')." (assignment #{$assignment->id})"
        );

        return back()->with('status', 'Assignment berhasil diubah.');
    }
}
