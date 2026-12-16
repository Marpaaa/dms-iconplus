<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GenerateAssignmentRequest;
use App\Models\Assignment;
use App\Models\KantorPerwakilan;
use App\Models\Notification;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Services\WhatsappReminderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
            // Salin reminder hanya berisi PA dari batch Generate
            // terbaru di KP ini, bukan semua PA lama petugas.
            $latestBatchKey = Assignment::query()
                ->whereNotNull('batch_key')
                ->whereHas('paOrder', function ($query) use ($selectedKantorPerwakilan, $regionIds) {
                    $query->where(function ($query) use ($selectedKantorPerwakilan, $regionIds) {
                        $query->where('kantor_perwakilan_id', $selectedKantorPerwakilan->id);
                        if ($regionIds !== []) {
                            $query->orWhere(function ($query) use ($regionIds) {
                                $query->whereNull('kantor_perwakilan_id')
                                    ->whereIn('region_id', $regionIds);
                            });
                        }
                    });
                })
                ->orderByDesc('id')
                ->value('batch_key');
            $officers = Officer::query()
                ->with(['currentPaOrders' => function ($query) use ($selectedKantorPerwakilan, $regionIds, $latestBatchKey) {
                    $query->where(function ($query) use ($selectedKantorPerwakilan, $regionIds) {
                        $query->where('kantor_perwakilan_id', $selectedKantorPerwakilan->id);
                        if ($regionIds !== []) {
                            $query->orWhere(function ($query) use ($regionIds) {
                                $query->whereNull('kantor_perwakilan_id')
                                    ->whereIn('region_id', $regionIds);
                            });
                        }
                    })
                        ->when(
                            $latestBatchKey,
                            fn ($query) => $query->whereExists(function ($sub) use ($latestBatchKey) {
                                $sub->select(DB::raw(1))
                                    ->from('assignments')
                                    ->whereColumn('assignments.pa_id', 'pa_orders.id')
                                    ->whereColumn('assignments.officer_id', 'pa_orders.current_officer_id')
                                    ->where('assignments.batch_key', $latestBatchKey)
                                    ->whereNull('assignments.released_at');
                            }),
                            fn ($query) => $query->whereRaw('1 = 0')
                        )
                        ->whereIn('current_status', [
                            PaOrder::STATUS_ASSIGNED,
                            PaOrder::STATUS_ON_PROGRESS,
                            PaOrder::STATUS_KENDALA,
                            PaOrder::STATUS_CLOSE_ICRM,
                            PaOrder::QC_STATUS_REJECTED,
                        ])
                        ->orderBy('assigned_date')
                        ->orderBy('pa_number');
                }])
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
        $batchReminderPas = collect();
        $batchTotal = 0;
        $batchPaIds = [];
        if ($batch && $selectedKantorPerwakilan && (int) $batch['kantor_perwakilan_id'] === $selectedKantorPerwakilan->id) {
            $batchPaIds = array_values(array_unique(array_map('intval', (array) ($batch['pa_ids'] ?? []))));
            $batchTotal = count($batchPaIds);
            $batchReminderPas = PaOrder::with('region')
                ->whereIn('id', $batchPaIds)
                ->orderBy('pa_number')
                ->get();
            $batchPas = $batchReminderPas->take(100);
        }

        // Daftar PA yang belum ditugaskan di KP ini. Satu search bar
        // mencari No PA, ID pelanggan, nama pelanggan, kabupaten,
        // kecamatan, dan kelurahan sekaligus. PA yang sudah masuk
        // batch tidak tampil lagi.
        $unassignedPas = collect();
        $unassignedTotal = 0;
        $search = trim((string) $request->string('q'));

        if ($selectedKantorPerwakilan) {
            $unassignedQuery = $this->unassignedQuery($selectedKantorPerwakilan, $batchPaIds);
            $this->applyUnassignedSearch($unassignedQuery, $search);

            $unassignedPas = $unassignedQuery->orderBy('pa_date')->orderBy('pa_number')
                ->paginate(20)
                ->withQueryString();
            $unassignedTotal = $unassignedPas->total();
        }

        return view('admin.assignment.index', compact(
            'kantorPerwakilan', 'selectedKantorPerwakilan', 'officers', 'batch', 'batchPas', 'batchReminderPas', 'batchTotal',
            'unassignedPas', 'unassignedTotal', 'search'
        ));
    }

    private function unassignedQuery(KantorPerwakilan $office, array $excludePaIds = []): Builder
    {
        $regionIds = $office->regions()->pluck('regions.id')->all();

        return PaOrder::with('region')
            ->where('current_status', PaOrder::STATUS_UNASSIGNED)
            ->where(function ($query) use ($office, $regionIds) {
                $query->where('kantor_perwakilan_id', $office->id);
                if ($regionIds !== []) {
                    $query->orWhereIn('region_id', $regionIds);
                }
            })
            ->when($excludePaIds !== [], fn ($query) => $query->whereNotIn('id', $excludePaIds));
    }

    private function applyUnassignedSearch(Builder $query, string $search): Builder
    {
        $terms = collect(preg_split('/[\s,]+/u', $search) ?: [])
            ->map(fn ($term) => trim((string) $term))
            ->filter()
            ->values();

        foreach ($terms as $term) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
            $query->where(function ($query) use ($like) {
                $query->where('pa_number', 'like', $like)
                    ->orWhere('customer_id', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('wilayah', 'like', $like)
                    ->orWhere('kecamatan', 'like', $like)
                    ->orWhere('kelurahan', 'like', $like)
                    ->orWhereHas('region', function ($regionQuery) use ($like) {
                        $regionQuery->where('kabupaten_kota', 'like', $like)
                            ->orWhere('kecamatan', 'like', $like)
                            ->orWhere('kelurahan', 'like', $like);
                    });
            });
        }

        return $query;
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
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'NAMA PELANGGAN', 'ID PLN', 'TELEPON', 'ALAMAT', 'WILAYAH', 'KP', 'TANGGAL PA', 'CATATAN', 'LATITUDE', 'LONGITUDE', 'KATEGORI PA', 'STATUS']], null, 'A1');
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'] as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->getStyle('I2:I500')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        foreach (['M' => '"All,Prioritas"', 'N' => '"ANOMALI,DONE,ON PROGRESS"'] as $column => $options) {
            $validation = $sheet->getDataValidation($column . '2:' . $column . '500');
            $validation->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
            $validation->setFormula1($options);
            $validation->setAllowBlank(true);
            $validation->setShowDropDown(false);
        }

        $petunjuk = $spreadsheet->createSheet();
        $petunjuk->setTitle('Petunjuk');
        $petunjuk->fromArray([
            ['Cara pakai template ini'],
            ['1. Template ini sama dengan template Master Data PA. Isi kolom NO PA dengan nomor PA yang mau dibagikan ke petugas.'],
            ['2. Kolom ID PELANGGAN, NAMA PELANGGAN, ID PLN, TELEPON, ALAMAT, WILAYAH, KP, TANGGAL PA, CATATAN, LATITUDE, dan LONGITUDE boleh dikosongkan.'],
            ['3. Kolom WILAYAH diisi format Kabupaten, Kecamatan, Kelurahan (mis. Sukabumi, Simpenan, Cidadap).'],
            ['4. Satu baris = satu PA. Upload file ini di halaman Auto-Assignment, pilih KP, lalu pilih petugas.'],
            ['5. Hanya PA berstatus UNASSIGNED di KP yang dipilih yang bisa dibagikan.'],
            ['6. PA yang belum ada di Master Data PA akan dibuat baru (status UNASSIGNED) dan langsung masuk Master PA.'],
            ['7. PA yang sudah ditugaskan atau di luar KP akan dilewati dan dilaporkan.'],
            ['8. Kolom KATEGORI PA diisi All atau Prioritas (kosong = All). Kolom STATUS diisi ANOMALI, DONE, atau ON PROGRESS (kosong = ON PROGRESS / PA open); yang bisa dibagikan hanya PA open.'],
            ['9. Template lama 3 kolom (NO PA, ID PELANGGAN, CATATAN) masih bisa diupload.'],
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
        ], [
            'pa_file.required' => 'Pilih File Excel Batch PA dulu, baru pencet Preview Batch.',
            'pa_file.extensions' => 'File Batch PA harus berformat .xlsx, .xls, atau .csv.',
            'pa_file.max' => 'File Batch PA tidak boleh lebih besar dari 2 MB.',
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
                // langsung masuk Master PA (UNASSIGNED, KP terpilih).
                $wilayah = PaOrder::normalizeWilayahInput($row['wilayah'] ?? null, $row['kecamatan'] ?? null, $row['kelurahan'] ?? null);
                $pa = PaOrder::firstOrCreate(
                    ['pa_number' => $number],
                    [
                        'customer_id' => $row['customer_id'],
                        'customer_name' => $row['customer_name'] ?: ($row['customer_id'] ?: $number),
                        'id_pln' => $row['id_pln'] ?? null,
                        'contact_phone' => $row['contact_phone'] ?? null,
                        'address' => $row['address'] ?? null,
                        'notes' => $row['notes'],
                        'wilayah' => $wilayah['wilayah'],
                        'kecamatan' => $wilayah['kecamatan'],
                        'kelurahan' => $wilayah['kelurahan'],
                        'kantor_perwakilan_id' => $office->id,
                        'region_id' => null,
                        'latitude' => $row['latitude'] ?? null,
                        'longitude' => $row['longitude'] ?? null,
                        'geocode_status' => ($row['latitude'] ?? null) !== null && ($row['longitude'] ?? null) !== null ? PaOrder::GEOCODE_STATUS_OK : null,
                        'pa_date' => $row['pa_date'] ?? now()->toDateString(),
                        'kategori_pa' => PaOrder::normalizeKategoriPa($row['kategori_pa'] ?? null),
                        'current_status' => match (mb_strtoupper(trim((string) ($row['status'] ?? '')))) {
                            'DONE' => PaOrder::STATUS_DONE,
                            'ANOMALI' => PaOrder::STATUS_KENDALA,
                            default => PaOrder::STATUS_UNASSIGNED,
                        },
                        'completed_at' => mb_strtoupper(trim((string) ($row['status'] ?? ''))) === 'DONE' ? now() : null,
                    ]
                );

                if ($pa->wasRecentlyCreated) {
                    $createdCount++;
                }
            } else {
                $changes = [];
                if (filled($row['customer_name'] ?? null)
                    && (blank($pa->customer_name) || $pa->customer_name === $pa->customer_id || $pa->customer_name === $pa->pa_number)) {
                    $changes['customer_name'] = $row['customer_name'];
                }
                if (filled($row['kategori_pa'] ?? null)
                    && $pa->kategori_pa !== PaOrder::normalizeKategoriPa($row['kategori_pa'])) {
                    $changes['kategori_pa'] = PaOrder::normalizeKategoriPa($row['kategori_pa']);
                }
                $importedStatus = mb_strtoupper(trim((string) ($row['status'] ?? '')));
                if (in_array($importedStatus, ['ANOMALI', 'DONE'], true)) {
                    $changes['current_status'] = $importedStatus === 'DONE'
                        ? PaOrder::STATUS_DONE
                        : PaOrder::STATUS_KENDALA;
                    $changes['current_officer_id'] = null;
                    $changes['assigned_date'] = null;
                    $changes['kendala_reason_id'] = null;
                    $changes['completed_at'] = $importedStatus === 'DONE' ? ($pa->completed_at ?? now()) : null;
                }
                if ($changes !== []) {
                    if (isset($changes['current_status'])) {
                        $changes['updated_at'] = now();
                        \Illuminate\Support\Facades\DB::table('pa_orders')->where('id', $pa->id)->update($changes);
                        $pa->refresh();
                    } else {
                        $pa->update($changes);
                    }
                }
            }

            $inScope = (int) $pa->kantor_perwakilan_id === $office->id
                || in_array($pa->region_id, $regionIds, true);

            if (! $inScope) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Di luar wilayah ' . $office->nama];
                continue;
            }

            if ($pa->current_status !== PaOrder::STATUS_UNASSIGNED) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Status ' . $pa->display_status . ', tidak masuk batch assignment'];
                continue;
            }

            $paIds[] = $pa->id;
        }

        session(['assignment_batch' => [
            'kantor_perwakilan_id' => $office->id,
            'pa_ids' => $paIds,
            'file_pa_ids' => $paIds,
            'skipped' => $skipped,
            'created_count' => $createdCount,
        ]]);

        $status = count($paIds) . ' PA siap dibagikan';
        if ($createdCount > 0) {
            $status .= ' (' . $createdCount . ' baru masuk Master PA)';
        }
        $status .= ', ' . count($skipped) . ' dilewati.';
        $status .= ' Pilih petugas lalu Generate Tugas.';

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
            'pa_ids' => ['nullable', 'array'],
            'pa_ids.*' => ['required', 'integer', 'exists:pa_orders,id'],
            'select_all_filtered' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:255'],
        ]);

        $office = KantorPerwakilan::findOrFail($data['kantor_perwakilan_id']);
        $batch = session('assignment_batch');

        // Batch yang masih aktif untuk KP lain diganti dengan batch KP ini.
        $replaced = $batch && (int) ($batch['kantor_perwakilan_id'] ?? 0) !== $office->id;
        $paIds = $replaced ? [] : array_values(array_unique(array_map('intval', (array) ($batch['pa_ids'] ?? []))));
        $skipped = $replaced ? [] : (array) ($batch['skipped'] ?? []);
        $requestedIds = array_values(array_unique(array_map('intval', (array) ($data['pa_ids'] ?? []))));

        if (! empty($data['select_all_filtered'])) {
            $filteredQuery = $this->unassignedQuery($office, $paIds);
            $this->applyUnassignedSearch($filteredQuery, trim((string) ($data['q'] ?? '')));
            $requestedIds = array_values(array_unique(array_merge(
                $requestedIds,
                $filteredQuery->pluck('id')->map(fn ($id) => (int) $id)->all()
            )));
        }

        if ($requestedIds === []) {
            return back()->withErrors([
                'pa_ids' => 'Centang minimal satu PA, atau pilih semua hasil pencarian.',
            ]);
        }

        $eligibleIds = $this->unassignedQuery($office)
            ->whereIn('id', $requestedIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $addedIds = array_values(array_diff($eligibleIds, $paIds));
        $added = count($addedIds);
        $notAdded = count($requestedIds) - count($eligibleIds);
        $paIds = array_values(array_unique(array_merge($paIds, $addedIds)));

        session(['assignment_batch' => [
            'kantor_perwakilan_id' => $office->id,
            'pa_ids' => $paIds,
            'file_pa_ids' => $replaced ? [] : array_values(array_unique(array_map('intval', (array) ($batch['file_pa_ids'] ?? [])))),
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
            ->route('admin.assignments.index', array_filter([
                'kantor_perwakilan_id' => $office->id,
                'q' => $data['q'] ?? null,
            ], fn ($value) => filled($value)))
            ->with('status', $message);
    }

    public function removeFromBatch(Request $request)
    {
        $this->authorize('generateAssignment');

        $data = $request->validate([
            'kantor_perwakilan_id' => ['required', 'exists:kantor_perwakilan,id'],
            'pa_id' => ['nullable', 'integer', 'exists:pa_orders,id'],
            'pa_ids' => ['nullable', 'array'],
            'pa_ids.*' => ['integer', 'exists:pa_orders,id'],
            'select_all_batch' => ['nullable', 'boolean'],
        ]);

        $removeIds = array_values(array_unique(array_filter(array_map('intval', array_merge(
            isset($data['pa_id']) ? [$data['pa_id']] : [],
            (array) ($data['pa_ids'] ?? [])
        )))));

        $batch = session('assignment_batch');
        if (! empty($data['select_all_batch']) && $batch) {
            $removeIds = array_values(array_unique(array_map('intval', (array) ($batch['pa_ids'] ?? []))));
        }
        if ($batch && (int) ($batch['kantor_perwakilan_id'] ?? 0) === (int) $data['kantor_perwakilan_id']) {
            $batch['pa_ids'] = array_values(array_filter(
                array_map('intval', (array) ($batch['pa_ids'] ?? [])),
                fn ($id) => ! in_array($id, $removeIds, true)
            ));
            $batch['file_pa_ids'] = array_values(array_filter(
                array_map('intval', (array) ($batch['file_pa_ids'] ?? [])),
                fn ($id) => ! in_array($id, $removeIds, true)
            ));
            session(['assignment_batch' => $batch]);
        }

        return redirect()
            ->route('admin.assignments.index', ['kantor_perwakilan_id' => $data['kantor_perwakilan_id']])
            ->with('status', count($removeIds) . ' PA dikeluarkan dari batch.');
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
        $officers = Officer::query()->with('region')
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

        // Satu reminder per petugas berisi daftar detail semua PA yang
        // baru dibagikan ke petugas itu.
        foreach ($officers as $officer) {
            $assignedPaOrders = $result['officer_pa_orders'][$officer->id] ?? [];
            $assignedToOfficer = count($assignedPaOrders);
            if ($assignedToOfficer < 1) {
                continue;
            }
            $message = app(WhatsappReminderService::class)->buildPaListMessage($assignedPaOrders);
            app(WhatsappReminderService::class)->send($officer, $message, $office->nama, $assignedToOfficer);

            // Notifikasi lonceng di aplikasi petugas.
            if ($officer->user_id) {
                Notification::create([
                    'user_id' => $officer->user_id,
                    'channel' => 'assignment',
                    'message' => "Penugasan baru: {$assignedToOfficer} PA ditugaskan ke kamu di {$office->nama}. Ketuk untuk melihat tugas.",
                    'sent_at' => now(),
                    'status' => 'sent',
                ]);
            }
        }

        $message = "{$result['assigned']} PA berhasil dibagikan ke {$result['officers_count']} petugas di {$office->nama}.";

        if ($result['skipped'] > 0) {
            $message .= " {$result['skipped']} PA dilewati (sudah tidak UNASSIGNED saat diproses).";
        }

        return back()->with('status', $message);
    }

    private function runBatchGenerate(Collection $officers, array $paIds): array
    {
        // Satu penanda untuk seluruh batch Generate terakhir, baik PA
        // masuk lewat upload file maupun dicentang dari daftar.
        $batchKey = (string) Str::uuid();
        $candidates = PaOrder::query()
            ->whereIn('id', $paIds)
            ->where('current_status', PaOrder::STATUS_UNASSIGNED)
            ->orderBy('pa_number')
            ->get();

        $totalAssigned = 0;
        $officerIds = $officers->pluck('id')->values();
        $officerIndex = 0;
        $officerCounts = [];
        $officerPaOrders = [];

        foreach ($candidates as $pa) {
            $officerId = $officerIds[$officerIndex % $officerIds->count()];
            $officerIndex++;
            $this->assignOnePa($pa, $officerId, $batchKey);
            $officerCounts[$officerId] = ($officerCounts[$officerId] ?? 0) + 1;
            $officerPaOrders[$officerId][] = $pa;
            $totalAssigned++;
        }

        return [
            'assigned' => $totalAssigned,
            'officers_count' => $officers->count(),
            'officer_counts' => $officerCounts,
            'officer_pa_orders' => $officerPaOrders,
            'skipped' => count($paIds) - $totalAssigned,
        ];
    }

    /**
     * Baca file batch. Template baru sama dengan Master PA (12 kolom)
     * dan dibaca berdasarkan nama header; template lama 3 kolom
     * (NO PA, ID PELANGGAN, CATATAN) tetap diterima.
     */
    private function readBatchRowsFromFile(UploadedFile $file): array
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        $headerMap = [];
        foreach ($rows as $row) {
            $first = mb_strtolower(trim((string) ($row[0] ?? '')));
            if (! in_array($first, ['no pa', 'no. pa', 'pa_number', 'pa number'], true)) {
                continue;
            }
            foreach ($row as $index => $cell) {
                $key = str_replace([' ', '_', '.'], '', mb_strtolower(trim((string) $cell)));
                if ($key !== '') {
                    $headerMap[$key] = $index;
                }
            }
            break;
        }
        $isNewTemplate = isset($headerMap['namapelanggan'])
            || isset($headerMap['idpln'])
            || isset($headerMap['tanggalpa'])
            || isset($headerMap['latitude']);

        $batchRows = [];
        foreach ($rows as $row) {
            $number = trim((string) ($row[0] ?? ''));

            if ($number === '') {
                continue;
            }

            if (in_array(mb_strtolower($number), ['no pa', 'no. pa', 'pa_number', 'pa number'], true)) {
                continue;
            }

            if ($isNewTemplate) {
                $get = fn (string $key): string => isset($headerMap[$key])
                    ? trim((string) ($row[$headerMap[$key]] ?? ''))
                    : '';
                $paDate = $get('tanggalpa');
                $latitude = $get('latitude');
                $longitude = $get('longitude');
                $batchRows[] = [
                    'pa_number' => $number,
                    'customer_id' => $get('idpelanggan') ?: null,
                    'customer_name' => $get('namapelanggan') ?: null,
                    'id_pln' => $get('idpln') ?: null,
                    'contact_phone' => $get('telepon') ?: null,
                    'address' => $get('alamat') ?: null,
                    'wilayah' => $get('wilayah') ?: null,
                    'kecamatan' => $get('kecamatan') ?: null,
                    'kelurahan' => $get('kelurahan') ?: null,
                    'notes' => $get('catatan') ?: null,
                    'pa_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $paDate) ? $paDate : null,
                    'latitude' => is_numeric(str_replace(',', '.', $latitude)) ? (float) str_replace(',', '.', $latitude) : null,
                    'longitude' => is_numeric(str_replace(',', '.', $longitude)) ? (float) str_replace(',', '.', $longitude) : null,
                    'kategori_pa' => $get('kategoripa') ?: null,
                    'status' => $get('status') ?: null,
                ];
            } else {
                $customerId = trim((string) ($row[1] ?? ''));
                $notes = trim((string) ($row[2] ?? ''));

                $batchRows[] = [
                    'pa_number' => $number,
                    'customer_id' => $customerId !== '' ? $customerId : null,
                    'customer_name' => null,
                    'notes' => $notes !== '' ? $notes : null,
                ];
            }
        }

        return $batchRows;
    }

    private function assignOnePa(PaOrder $pa, int $officerId, ?string $batchKey = null): void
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
            'batch_key' => $batchKey,
        ]);

        $pa->statusLogs()->create([
            'from_status' => PaOrder::STATUS_UNASSIGNED,
            'to_status' => PaOrder::STATUS_ASSIGNED,
            'changed_by' => auth()->id(),
            'changed_at' => now(),
        ]);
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
