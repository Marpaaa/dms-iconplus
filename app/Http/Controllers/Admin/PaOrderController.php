<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\GeocodePaAddress;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CorrectPaRequest;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PaOrderController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', PaOrder::class);

        $query = PaOrder::with(['region', 'currentOfficer'])
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search')->trim();

                $query->where(function ($query) use ($search) {
                    $query->where('pa_number', 'like', "%{$search}%")
                        ->orWhere('customer_id', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('status'), fn ($query) => $query->where('current_status', $request->input('status')))
            ->when($request->filled('geocode_status'), fn ($query) => $query->where('geocode_status', $request->input('geocode_status')))
            ->when($request->filled('region_id'), fn ($query) => $query->where('region_id', $request->integer('region_id')))
            ->when($request->filled('officer_id'), fn ($query) => $query->where('current_officer_id', $request->integer('officer_id')))
            ->when($request->filled('pa_date'), fn ($query) => $query->whereDate('pa_date', $request->input('pa_date')))
            ->orderByDesc('pa_date')
            ->orderBy('pa_number');

        return view('admin.pa.index', [
            'paOrders' => $query->paginate(25)->withQueryString(),
            'regions' => Region::query()
                ->whereNull('kecamatan')
                ->whereNull('kelurahan')
                ->orderBy('kabupaten_kota')
                ->get()
                ->unique('kabupaten_kota')
                ->values(),
            'officers' => Officer::query()->where('is_active', true)->orderBy('name')->get(),
            'statuses' => [
                PaOrder::STATUS_UNASSIGNED,
                PaOrder::STATUS_ASSIGNED,
                PaOrder::STATUS_ON_PROGRESS,
                PaOrder::STATUS_DONE,
                PaOrder::STATUS_KENDALA,
            ],
            'geocodeStatuses' => [
                PaOrder::GEOCODE_STATUS_PENDING => 'Menunggu geocoding',
                PaOrder::GEOCODE_STATUS_OK => 'Lokasi ditemukan',
                PaOrder::GEOCODE_STATUS_FAILED => 'Perlu tindakan',
            ],
            'kecamatanList' => Region::query()->whereNotNull('kecamatan')->distinct()->orderBy('kecamatan')->pluck('kecamatan'),
            'kelurahanList' => Region::query()->whereNotNull('kelurahan')->distinct()->orderBy('kelurahan')->pluck('kelurahan'),
        ]);
    }

    public function show(PaOrder $paOrder)
    {
        $this->authorize('view', $paOrder);

        $paOrder->load(['region', 'currentOfficer', 'kendalaReason', 'evidences', 'statusLogs.changedBy']);

        return view('admin.pa.show', [
            'paOrder' => $paOrder,
            'regions' => Region::query()
                ->whereNull('kecamatan')
                ->whereNull('kelurahan')
                ->orderBy('kabupaten_kota')
                ->get()
                ->unique('kabupaten_kota')
                ->values(),
            'kecamatanList' => Region::query()->whereNotNull('kecamatan')->distinct()->orderBy('kecamatan')->pluck('kecamatan'),
            'kelurahanList' => Region::query()->whereNotNull('kelurahan')->distinct()->orderBy('kelurahan')->pluck('kelurahan'),
        ]);
    }

    /**
     * Ubah data PA dari halaman detail. Semua field bisa diubah KECUALI
     * petugas (penugasan hanya lewat Auto-Assignment) dan status (lewat
     * form Koreksi). Kecamatan/Kelurahan mengikuti logika yang sama
     * seperti store(): menunjuk baris wilayah sedetail itu.
     */
    public function update(Request $request, PaOrder $paOrder)
    {
        $this->authorize('update', $paOrder);

        $data = $request->validate([
            'pa_number' => ['required', 'string', 'max:255', Rule::unique('pa_orders', 'pa_number')->ignore($paOrder->id)],
            'customer_id' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['required', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id', 'required_with:kecamatan,kelurahan'],
            'kecamatan' => ['nullable', 'string', 'max:150'],
            'kelurahan' => ['nullable', 'string', 'max:150'],
            'pa_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $region = $data['region_id'] ? Region::find($data['region_id']) : null;
        $kecamatan = $data['kecamatan'] ? trim($data['kecamatan']) : null;
        $kelurahan = $data['kelurahan'] ? trim($data['kelurahan']) : null;

        if ($region && ($kecamatan || $kelurahan)) {
            $region = Region::firstOrCreate(
                [
                    'kabupaten_kota' => $region->kabupaten_kota,
                    'kecamatan' => $kecamatan,
                    'kelurahan' => $kelurahan,
                ],
                ['kantor_perwakilan_id' => $region->kantor_perwakilan_id]
            );
        }

        $paOrder->update([
            'pa_number' => trim($data['pa_number']),
            'customer_id' => $data['customer_id'] ? trim($data['customer_id']) : null,
            'customer_name' => trim($data['customer_name']),
            'contact_phone' => $data['contact_phone'] ? trim($data['contact_phone']) : null,
            'address' => $data['address'] ? trim($data['address']) : null,
            'notes' => $data['notes'] ? trim($data['notes']) : null,
            'region_id' => $region?->id,
            'kantor_perwakilan_id' => $region?->kantor_perwakilan_id,
            'pa_date' => $data['pa_date'],
        ]);

        return back()->with('status', 'PA ' . trim($data['pa_number']) . ' berhasil diperbarui.');
    }

    public function updateCoordinates(Request $request, PaOrder $paOrder)
    {
        $this->authorize('update', $paOrder);

        $coordinates = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $paOrder->update([
            ...$coordinates,
            'geocode_status' => PaOrder::GEOCODE_STATUS_OK,
            'geocode_error' => null,
        ]);

        AuditLogger::log(
            'pa_coordinates_updated',
            'PaOrder',
            $paOrder->id,
            sprintf('Koordinat PA %s diisi manual: %s, %s.', $paOrder->pa_number, $coordinates['latitude'], $coordinates['longitude'])
        );

        return back()->with('status', 'Koordinat pelanggan berhasil disimpan.');
    }

    public function queueGeocoding(Request $request, PaOrder $paOrder)
    {
        $this->authorize('update', $paOrder);

        if (is_numeric($paOrder->latitude) && is_numeric($paOrder->longitude)) {
            return back()->with('status', 'Koordinat PA sudah tersedia; ubah koordinat manual bila perlu diperbaiki.');
        }

        $paOrder->update([
            'geocode_status' => PaOrder::GEOCODE_STATUS_PENDING,
            'geocode_error' => null,
        ]);

        GeocodePaAddress::dispatch($paOrder->id);

        return back()->with('status', 'Geocoding PA masuk antrean. Muat ulang halaman setelah worker selesai.');
    }

    /**
     * Template Excel import Master PA: NO PA | ID PELANGGAN | WILAYAH | CATATAN.
     * WILAYAH diisi nama kabupaten/kota sesuai Master Wilayah.
     */
    public function template()
    {
        $this->authorize('uploadPa');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Import PA');
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'WILAYAH', 'CATATAN']], null, 'A1');
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (['A', 'B', 'C', 'D'] as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $petunjuk = $spreadsheet->createSheet();
        $petunjuk->setTitle('Petunjuk');
        $petunjuk->fromArray([
            ['Cara pakai template ini'],
            ['1. Isi kolom NO PA dengan nomor PA (wajib, tidak boleh sama dengan yang sudah ada).'],
            ['2. Kolom ID PELANGGAN dan CATATAN boleh dikosongkan.'],
            ['3. Kolom WILAYAH diisi nama kabupaten/kota sesuai Master Wilayah (mis. Kota Bandung). Kalau dikosongkan, PA dibuat tanpa wilayah.'],
            ['4. Satu baris = satu PA. Upload file ini di halaman Master Data PA.'],
            ['5. PA yang sudah ada atau wilayahnya tidak ditemukan akan dilewati dan dilaporkan.'],
        ], null, 'A1');
        $petunjuk->getColumnDimension('A')->setAutoSize(true);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-import-pa.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Import Excel ke Master Data PA. PA baru dibuat UNASSIGNED dengan
     * tanggal hari ini; PA yang sudah ada atau wilayahnya tidak ditemukan
     * dilewati dan dilaporkan.
     */
    public function import(Request $request)
    {
        $this->authorize('uploadPa');

        $request->validate([
            'pa_file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:2048'],
        ]);

        try {
            $rows = $this->readImportRowsFromFile($request->file('pa_file'));
        } catch (\Throwable) {
            return back()->withErrors([
                'pa_file' => 'File tidak bisa dibaca sebagai Excel/CSV. Pakai template Excel yang sudah disediakan.',
            ]);
        }

        if ($rows === []) {
            return back()->withErrors([
                'pa_file' => 'File tidak berisi nomor PA. Pakai template Excel (kolom pertama: NO PA).',
            ]);
        }

        $regionMap = $this->regionMapByKabupaten();
        $existing = PaOrder::query()
            ->whereIn('pa_number', array_column($rows, 'pa_number'))
            ->pluck('pa_number')
            ->map(fn ($number) => mb_strtoupper(trim($number)))
            ->all();

        $created = 0;
        $skipped = [];
        $seen = [];
        foreach ($rows as $row) {
            $number = $row['pa_number'];
            $key = mb_strtoupper(trim($number));

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if (in_array($key, $existing, true)) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Sudah ada di Master Data PA'];
                continue;
            }

            $region = null;
            if ($row['wilayah'] !== null) {
                $region = $regionMap[mb_strtolower(trim($row['wilayah']))] ?? null;

                if (! $region) {
                    $skipped[] = ['pa_number' => $number, 'alasan' => 'Wilayah tidak ditemukan'];
                    continue;
                }
            }

            PaOrder::firstOrCreate(
                ['pa_number' => $number],
                [
                    'customer_id' => $row['customer_id'],
                    'customer_name' => $row['customer_id'] ?: $number,
                    'notes' => $row['notes'],
                    'region_id' => $region?->id,
                    'kantor_perwakilan_id' => $region?->kantor_perwakilan_id,
                    'pa_date' => now()->toDateString(),
                    'current_status' => PaOrder::STATUS_UNASSIGNED,
                ]
            );
            $created++;
        }

        $message = $created . ' PA baru masuk Master Data PA.';
        if ($skipped !== []) {
            $message .= ' ' . count($skipped) . ' dilewati.';
        }

        return back()->with('status', $message)->with('pa_import_skipped', array_slice($skipped, 0, 20));
    }

    /**
     * Tambah satu PA secara manual dari halaman Master Data PA.
     */
    public function store(Request $request)
    {
        $this->authorize('uploadPa');

        $data = $request->validate([
            'pa_number' => ['required', 'string', 'max:255', 'unique:pa_orders,pa_number'],
            'customer_id' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'region_id' => ['nullable', 'integer', 'exists:regions,id', 'required_with:kecamatan,kelurahan'],
            'kecamatan' => ['nullable', 'string', 'max:150'],
            'kelurahan' => ['nullable', 'string', 'max:150'],
            'pa_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $region = $data['region_id'] ? Region::find($data['region_id']) : null;
        $kecamatan = $data['kecamatan'] ? trim($data['kecamatan']) : null;
        $kelurahan = $data['kelurahan'] ? trim($data['kelurahan']) : null;

        // Kecamatan/Kelurahan diisi -> PA menunjuk baris wilayah yang
        // sedetail itu (dibuat kalau belum ada), KP-nya ikut wilayah induk.
        if ($region && ($kecamatan || $kelurahan)) {
            $region = Region::firstOrCreate(
                [
                    'kabupaten_kota' => $region->kabupaten_kota,
                    'kecamatan' => $kecamatan,
                    'kelurahan' => $kelurahan,
                ],
                ['kantor_perwakilan_id' => $region->kantor_perwakilan_id]
            );
        }

        PaOrder::create([
            'pa_number' => trim($data['pa_number']),
            'customer_id' => $data['customer_id'] ? trim($data['customer_id']) : null,
            'customer_name' => $data['customer_id'] ? trim($data['customer_id']) : trim($data['pa_number']),
            'contact_phone' => $data['contact_phone'] ? trim($data['contact_phone']) : null,
            'address' => $data['address'] ? trim($data['address']) : null,
            'notes' => $data['notes'] ? trim($data['notes']) : null,
            'region_id' => $region?->id,
            'kantor_perwakilan_id' => $region?->kantor_perwakilan_id,
            'pa_date' => $data['pa_date'],
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);

        return back()->with('status', 'PA ' . trim($data['pa_number']) . ' berhasil ditambahkan ke Master Data PA.');
    }

    private function readImportRowsFromFile(UploadedFile $file): array
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        $importRows = [];
        foreach ($rows as $row) {
            $number = trim((string) ($row[0] ?? ''));

            if ($number === '') {
                continue;
            }

            if (in_array(mb_strtolower($number), ['no pa', 'no. pa', 'pa_number', 'pa number'], true)) {
                continue;
            }

            $customerId = trim((string) ($row[1] ?? ''));
            $wilayah = trim((string) ($row[2] ?? ''));
            $notes = trim((string) ($row[3] ?? ''));

            $importRows[] = [
                'pa_number' => $number,
                'customer_id' => $customerId !== '' ? $customerId : null,
                'wilayah' => $wilayah !== '' ? $wilayah : null,
                'notes' => $notes !== '' ? $notes : null,
            ];
        }

        return $importRows;
    }

    /**
     * Peta nama kabupaten/kota (huruf kecil) ke Region. Kalau ada beberapa
     * baris dengan nama yang sama, yang didahulukan adalah wilayah induk
     * (tanpa kecamatan/kelurahan).
     */
    private function regionMapByKabupaten(): array
    {
        $map = [];
        $regions = Region::query()->orderBy('kabupaten_kota')->get();

        foreach ($regions as $region) {
            $key = mb_strtolower(trim((string) $region->kabupaten_kota));

            if (! isset($map[$key])) {
                $map[$key] = $region;
                continue;
            }

            $current = $map[$key];
            $currentIsChild = $current->kecamatan !== null || $current->kelurahan !== null;
            $candidateIsParent = $region->kecamatan === null && $region->kelurahan === null;

            if ($currentIsChild && $candidateIsParent) {
                $map[$key] = $region;
            }
        }

        return $map;
    }
    /**
     * Koreksi manual oleh Admin (Blueprint 11.3). PaOrderObserver otomatis
     * mencatat field apa yang berubah; di sini kita tambahkan log eksplisit
     * berisi ALASAN koreksi (correction_reason), yang tidak bisa ditebak
     * otomatis oleh Observer.
     */
    public function correct(CorrectPaRequest $request, PaOrder $paOrder)
    {
        $data = $request->validated();
        $fromStatus = $paOrder->current_status;
        $toStatus = $data['current_status'];

        // Bersihkan field yang jadi basi kalau status baru bukan lagi DONE/
        // KENDALA -- supaya perhitungan aging ($paOrder->aging pakai
        // completed_at) dan data kendala tidak menyesatkan setelah dikoreksi.
        $extra = [];
        if ($toStatus !== PaOrder::STATUS_DONE) {
            $extra['completed_at'] = null;
        }
        if ($toStatus !== PaOrder::STATUS_KENDALA) {
            $extra['kendala_reason_id'] = null;
        }
        if (! in_array($toStatus, [PaOrder::STATUS_ON_PROGRESS, PaOrder::STATUS_DONE, PaOrder::STATUS_KENDALA], true)) {
            $extra['started_at'] = null;
        }

        $paOrder->correctStatus(array_merge(['current_status' => $toStatus], $extra));

        // Riwayat status resmi (dipakai halaman Riwayat) -- sebelumnya cuma
        // tercatat di audit_logs, sekarang konsisten dengan alur lain
        // (TaskController, AssignmentController) yang selalu menulis ke sini.
        $paOrder->statusLogs()->create([
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $request->user()->id,
            'note' => "[Koreksi Admin] {$data['correction_reason']}",
            'changed_at' => now(),
        ]);

        AuditLogger::log(
            action: 'correct_done_pa_reason',
            entity: 'PaOrder',
            entityId: $paOrder->id,
            detail: $data['correction_reason'],
        );

        return back()->with('status', "PA {$paOrder->pa_number} berhasil dikoreksi.");
    }
}
