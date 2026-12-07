<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\GeocodePaAddress;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CorrectPaRequest;
use App\Models\KantorPerwakilan;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Services\AuditLogger;
use App\Support\PaginationOptions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class PaOrderController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', PaOrder::class);
        $perPage = PaginationOptions::resolve($request->query('per_page'), 25);

        $query = PaOrder::with(['region', 'currentOfficer'])
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->string('search')->trim();

                $query->where(function ($query) use ($search) {
                    $query->where('pa_number', 'like', "%{$search}%")
                        ->orWhere('customer_id', 'like', "%{$search}%")
                        ->orWhere('customer_name', 'like', "%{$search}%")
                        ->orWhere('wilayah', 'like', "%{$search}%")
                        ->orWhere('kecamatan', 'like', "%{$search}%")
                        ->orWhere('kelurahan', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('status'), fn ($query) => $query->where('current_status', $request->input('status')))
            ->when($request->filled('geocode_status'), fn ($query) => $query->where('geocode_status', $request->input('geocode_status')))
            ->wilayahParts(
                $request->input('kabupaten', $request->input('wilayah')),
                $request->input('kecamatan'),
                $request->input('kelurahan')
            )
            ->when($request->filled('kantor_perwakilan_id'), fn ($query) => $query->where('kantor_perwakilan_id', $request->integer('kantor_perwakilan_id')))
            ->when($request->filled('officer_id'), fn ($query) => $query->where('current_officer_id', $request->integer('officer_id')))
            ->when($request->filled('pa_date'), fn ($query) => $query->whereDate('pa_date', $request->input('pa_date')))
            ->orderByDesc('pa_date')
            ->orderBy('pa_number');

        return view('admin.pa.index', [
            'paOrders' => $query->paginate($perPage)->withQueryString(),
            'perPage' => $perPage,
            'kabupatenOptions' => $this->wilayahPartOptions('kabupaten'),
            'kecamatanOptions' => $this->wilayahPartOptions('kecamatan'),
            'kelurahanOptions' => $this->wilayahPartOptions('kelurahan'),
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
            'kantorPerwakilans' => KantorPerwakilan::query()->orderBy('nama')->get(),
        ]);
    }

    /** Pilihan filter wilayah hasil pecahan "Kabupaten, Kecamatan, Kelurahan". */
    private function wilayahPartOptions(string $part)
    {
        $options = collect();
        PaOrder::query()
            ->select(['wilayah', 'kecamatan', 'kelurahan'])
            ->distinct()
            ->get()
            ->each(function (PaOrder $paOrder) use ($options, $part) {
                $value = PaOrder::parseWilayahParts($paOrder->wilayah, $paOrder->kecamatan, $paOrder->kelurahan)[$part] ?? null;
                if (filled($value)) {
                    $options->push(trim((string) $value));
                }
            });

        $regionColumn = $part === 'kabupaten' ? 'kabupaten_kota' : $part;
        Region::query()->whereNotNull($regionColumn)->distinct()->pluck($regionColumn)
            ->each(fn ($value) => filled($value) && trim((string) $value) !== '-' ? $options->push(trim((string) $value)) : null);

        return $options->unique(fn ($value) => mb_strtolower($value))->sort()->values();
    }

    public function show(PaOrder $paOrder)
    {
        $this->authorize('view', $paOrder);

        $paOrder->load(['region', 'currentOfficer', 'kendalaReason', 'evidences', 'statusLogs.changedBy']);

        return view('admin.pa.show', [
            'paOrder' => $paOrder,
            'kantorPerwakilans' => KantorPerwakilan::query()->orderBy('nama')->get(),
        ]);
    }

    /**
     * Ubah data PA dari halaman detail. Semua field bisa diubah KECUALI
     * petugas (penugasan hanya lewat Auto-Assignment) dan status (lewat
     * form Koreksi). Wilayah/kecamatan/kelurahan diisi manual sebagai
     * teks di PA, KP dipilih dari dropdown (wajib).
     */
    public function update(Request $request, PaOrder $paOrder)
    {
        $this->authorize('update', $paOrder);

        $data = $request->validate([
            'pa_number' => ['required', 'string', 'max:255', Rule::unique('pa_orders', 'pa_number')->ignore($paOrder->id)],
            'customer_id' => ['nullable', 'string', 'max:255'],
            'id_pln' => ['nullable', 'string', 'max:255'],
            'customer_name' => ['required', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'wilayah' => ['nullable', 'string', 'max:255'],
            'kecamatan' => ['nullable', 'string', 'max:150'],
            'kelurahan' => ['nullable', 'string', 'max:150'],
            'kantor_perwakilan_id' => ['required', 'integer', 'exists:kantor_perwakilan,id'],
            'pa_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $wilayah = PaOrder::normalizeWilayahInput($data['wilayah'] ?? null, $data['kecamatan'] ?? null, $data['kelurahan'] ?? null);
        $paOrder->update([
            'pa_number' => trim($data['pa_number']),
            'customer_id' => $data['customer_id'] ? trim($data['customer_id']) : null,
            'id_pln' => $data['id_pln'] ? trim($data['id_pln']) : null,
            'customer_name' => trim($data['customer_name']),
            'contact_phone' => $data['contact_phone'] ? trim($data['contact_phone']) : null,
            'address' => $data['address'] ? trim($data['address']) : null,
            'notes' => $data['notes'] ? trim($data['notes']) : null,
            'wilayah' => $wilayah['wilayah'],
            'kecamatan' => $wilayah['kecamatan'],
            'kelurahan' => $wilayah['kelurahan'],
            'kantor_perwakilan_id' => $data['kantor_perwakilan_id'],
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
     * Template Excel import Master PA: NO PA | ID PELANGGAN | WILAYAH | KP | CATATAN | ID PLN.
     * WILAYAH diisi manual sebagai teks; KP diisi kode (BDG/CRB/TSM) atau nama KP.
     */
    public function template()
    {
        $this->authorize('uploadPa');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Import PA');
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'ID PLN', 'TELEPON', 'ALAMAT', 'WILAYAH', 'KP', 'TANGGAL PA', 'CATATAN', 'LATITUDE', 'LONGITUDE']], null, 'A1');
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K'] as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        // Kolom TANGGAL PA: format YYYY-MM-DD supaya terbaca konsisten saat import.
        $sheet->getStyle('H2:H500')->getNumberFormat()->setFormatCode('yyyy-mm-dd');

        $petunjuk = $spreadsheet->createSheet();
        $petunjuk->setTitle('Petunjuk');
        $petunjuk->fromArray([
            ['Cara pakai template ini'],
            ['1. Isi kolom NO PA dengan nomor PA (wajib, tidak boleh sama dengan yang sudah ada).'],
            ['2. Kolom ID PELANGGAN, ID PLN, TELEPON, ALAMAT, CATATAN, LATITUDE, dan LONGITUDE boleh dikosongkan.'],
            ['3. Kolom WILAYAH diisi format Kabupaten, Kecamatan, Kelurahan (mis. Sukabumi, Simpenan, Cidadap). Sistem otomatis memisahkannya menjadi kabupaten, kecamatan, dan kelurahan.'],
            ['4. Kolom KP diisi nama kota (Bandung / Tasikmalaya / Cirebon), kode (BDG/CRB/TSM), atau nama KP (mis. KP Bandung). Kalau KP tidak ditemukan, baris dilewati. Kalau dikosongkan, PA dibuat tanpa KP.'],
            ['5. Kolom TANGGAL PA diisi tanggal (format YYYY-MM-DD, mis. 2026-12-06). Kalau dikosongkan, dipakai tanggal hari ini.'],
            ['6. Kolom LATITUDE (-90 s.d. 90) dan LONGITUDE (-180 s.d. 180) diisi koordinat pelanggan. Kalau diisi, koordinat langsung tersimpan — tidak perlu input manual di detail PA.'],
            ['7. Satu baris = satu PA. Upload file ini di halaman Master Data PA.'],
            ['8. PA yang sudah ada akan dilewati dan dilaporkan.'],
            ['9. File template lama (6 kolom) dan template 13 kolom dengan KECAMATAN/KELURAHAN terpisah masih bisa diupload seperti biasa.'],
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
     * tanggal hari ini; WILAYAH disimpan langsung sebagai teks, KP
     * dicocokkan dari kode/nama. PA yang sudah ada atau KP-nya tidak
     * ditemukan dilewati dan dilaporkan.
     */
    public function import(Request $request)
    {
        $this->authorize('uploadPa');

        $request->validate([
            'pa_file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:10240'],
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

        $kpMap = $this->kpMap();
        $existing = PaOrder::query()
            ->whereIn('pa_number', array_column($rows, 'pa_number'))
            ->get()
            ->keyBy(fn (PaOrder $paOrder) => mb_strtoupper(trim($paOrder->pa_number)));

        $created = 0;
        $updated = 0;
        $skipped = [];
        $seen = [];
        foreach ($rows as $row) {
            $number = $row['pa_number'];
            $key = mb_strtoupper(trim($number));

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($existing->has($key)) {
                // File yang sama boleh di-upload ulang untuk melengkapi
                // koordinat dan memisahkan wilayah lama yang masih
                // berbentuk "Kabupaten, Kecamatan, Kelurahan".
                $paOrder = $existing->get($key);
                $wilayah = PaOrder::normalizeWilayahInput($row['wilayah'], $row['kecamatan'], $row['kelurahan']);
                $changes = [];
                if ($paOrder->latitude === null && $row['latitude'] !== null) {
                    $changes['latitude'] = $row['latitude'];
                }
                if ($paOrder->longitude === null && $row['longitude'] !== null) {
                    $changes['longitude'] = $row['longitude'];
                }
                if (($changes['latitude'] ?? $paOrder->latitude) !== null
                    && ($changes['longitude'] ?? $paOrder->longitude) !== null) {
                    $changes['geocode_status'] = PaOrder::GEOCODE_STATUS_OK;
                    $changes['geocode_error'] = null;
                }
                if (str_contains((string) $paOrder->wilayah, ',') || blank($paOrder->kecamatan) || blank($paOrder->kelurahan)) {
                    foreach (['wilayah', 'kecamatan', 'kelurahan'] as $field) {
                        if (filled($wilayah[$field]) && $paOrder->{$field} !== $wilayah[$field]) {
                            $changes[$field] = $wilayah[$field];
                        }
                    }
                }
                if ($changes !== []) {
                    $paOrder->update($changes);
                    $updated++;
                } else {
                    $skipped[] = ['pa_number' => $number, 'alasan' => 'Sudah ada di Master Data PA'];
                }
                continue;
            }

            $kantor = null;
            if ($row['kp'] !== null) {
                $kantor = $kpMap[mb_strtolower(trim($row['kp']))] ?? null;

                if (! $kantor) {
                    $skipped[] = ['pa_number' => $number, 'alasan' => 'KP tidak ditemukan'];
                    continue;
                }
            }

            $wilayah = PaOrder::normalizeWilayahInput($row['wilayah'], $row['kecamatan'], $row['kelurahan']);
            PaOrder::firstOrCreate(
                ['pa_number' => $number],
                [
                    'customer_id' => $row['customer_id'],
                    'id_pln' => $row['id_pln'],
                    'customer_name' => $row['customer_id'] ?: $number,
                    'contact_phone' => $row['contact_phone'],
                    'address' => $row['address'],
                    'notes' => $row['notes'],
                    'wilayah' => $wilayah['wilayah'],
                    'kecamatan' => $wilayah['kecamatan'],
                    'kelurahan' => $wilayah['kelurahan'],
                    'kantor_perwakilan_id' => $kantor?->id,
                    'latitude' => $row['latitude'],
                    'longitude' => $row['longitude'],
                    'geocode_status' => $row['latitude'] !== null && $row['longitude'] !== null ? PaOrder::GEOCODE_STATUS_OK : PaOrder::GEOCODE_STATUS_PENDING,
                    'pa_date' => $row['pa_date'] ?? now()->toDateString(),
                    'current_status' => PaOrder::STATUS_UNASSIGNED,
                ]
            );
            $created++;
        }

        $message = $created . ' PA baru masuk Master Data PA.';
        if ($updated > 0) {
            $message .= ' ' . $updated . ' PA lama dilengkapi koordinat/wilayahnya.';
        }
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
            'id_pln' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'wilayah' => ['nullable', 'string', 'max:255'],
            'kecamatan' => ['nullable', 'string', 'max:150'],
            'kelurahan' => ['nullable', 'string', 'max:150'],
            'kantor_perwakilan_id' => ['required', 'integer', 'exists:kantor_perwakilan,id'],
            'pa_date' => ['required', 'date'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'notes' => ['nullable', 'string'],
        ]);

        $wilayah = PaOrder::normalizeWilayahInput($data['wilayah'] ?? null, $data['kecamatan'] ?? null, $data['kelurahan'] ?? null);
        PaOrder::create([
            'pa_number' => trim($data['pa_number']),
            'customer_id' => filled($data['customer_id'] ?? null) ? trim($data['customer_id']) : null,
            'id_pln' => filled($data['id_pln'] ?? null) ? trim($data['id_pln']) : null,
            'customer_name' => filled($data['customer_id'] ?? null) ? trim($data['customer_id']) : trim($data['pa_number']),
            'contact_phone' => filled($data['contact_phone'] ?? null) ? trim($data['contact_phone']) : null,
            'address' => filled($data['address'] ?? null) ? trim($data['address']) : null,
            'notes' => filled($data['notes'] ?? null) ? trim($data['notes']) : null,
            'wilayah' => $wilayah['wilayah'],
            'kecamatan' => $wilayah['kecamatan'],
            'kelurahan' => $wilayah['kelurahan'],
            'kantor_perwakilan_id' => $data['kantor_perwakilan_id'],
            'pa_date' => $data['pa_date'],
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'geocode_status' => filled($data['latitude'] ?? null) && filled($data['longitude'] ?? null) ? PaOrder::GEOCODE_STATUS_OK : PaOrder::GEOCODE_STATUS_PENDING,
            'current_status' => PaOrder::STATUS_UNASSIGNED,
        ]);

        return back()->with('status', 'PA ' . trim($data['pa_number']) . ' berhasil ditambahkan ke Master Data PA.');
    }

    private function readImportRowsFromFile(UploadedFile $file): array
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        // Deteksi header: baris yang kolom pertamanya 'NO PA'.
        // Template baru (13 kolom, sama seperti form Tambah PA Manual)
        // dibaca berdasarkan nama header; template lama (6 kolom) tetap
        // dibaca dengan urutan kolom lamanya.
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

        $isNewTemplate = isset($headerMap['tanggalpa'])
            || isset($headerMap['latitude'])
            || isset($headerMap['longitude']);

        $importRows = [];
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
                $customerId = $get('idpelanggan');
                $idPln = $get('idpln');
                $contactPhone = $get('telepon');
                $address = $get('alamat');
                $wilayah = $get('wilayah');
                $kecamatan = $get('kecamatan');
                $kelurahan = $get('kelurahan');
                $kp = $get('kp');
                $notes = $get('catatan');
                $paDate = $this->parseImportDate($row[$headerMap['tanggalpa']] ?? null);
                $latitude = $this->parseImportCoordinate($row[$headerMap['latitude']] ?? null, -90, 90);
                $longitude = $this->parseImportCoordinate($row[$headerMap['longitude']] ?? null, -180, 180);
            } else {
                $customerId = trim((string) ($row[1] ?? ''));
                $wilayah = trim((string) ($row[2] ?? ''));
                $kp = trim((string) ($row[3] ?? ''));
                $notes = trim((string) ($row[4] ?? ''));
                $idPln = trim((string) ($row[5] ?? ''));
                $contactPhone = '';
                $address = '';
                $kecamatan = '';
                $kelurahan = '';
                $paDate = null;
                $latitude = null;
                $longitude = null;
            }

            $importRows[] = [
                'pa_number' => $number,
                'customer_id' => $customerId !== '' ? $customerId : null,
                'id_pln' => $idPln !== '' ? $idPln : null,
                'contact_phone' => $contactPhone !== '' ? $contactPhone : null,
                'address' => $address !== '' ? $address : null,
                'wilayah' => $wilayah !== '' ? $wilayah : null,
                'kecamatan' => $kecamatan !== '' ? $kecamatan : null,
                'kelurahan' => $kelurahan !== '' ? $kelurahan : null,
                'kp' => $kp !== '' ? $kp : null,
                'notes' => $notes !== '' ? $notes : null,
                'pa_date' => $paDate,
                'latitude' => $latitude,
                'longitude' => $longitude,
            ];
        }

        return $importRows;
    }

    /**
     * Tanggal dari kolom TANGGAL PA: terima 'YYYY-MM-DD', 'DD/MM/YYYY',
     * 'MM/DD/YYYY', atau serial tanggal Excel. Tidak dikenali -> null
     * (pemanggil memakai tanggal hari ini).
     */
    private function parseImportDate(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        if (is_numeric($value)) {
            try {
                return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        $text = trim((string) $value);

        foreach (['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!' . $format, $text);
            if ($parsed !== false && $parsed->format($format) === $text) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * Koordinat dari kolom LATITUDE/LONGITUDE: terima angka, atau teks
     * desimal koma ala Indonesia ('-6,9175'). Di luar rentang atau
     * tidak dikenali -> null (koordinat dikosongkan, PA tetap dibuat).
     */
    private function parseImportCoordinate(mixed $value, float $min, float $max): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $text = trim((string) $value);

        if (str_contains($text, ',') && ! str_contains($text, '.')) {
            $text = str_replace(',', '.', $text);
        }

        if (! is_numeric($text)) {
            return null;
        }

        $number = (float) $text;

        return $number >= $min && $number <= $max ? $number : null;
    }

    /**
     * Peta kode KP (BDG/CRB/TSM), nama KP ('KP Bandung'), dan nama
     * kota tanpa awalan 'KP ' ('Bandung') ke KantorPerwakilan, untuk
     * kolom KP di file import.
     */
    private function kpMap(): array
    {
        $map = [];

        foreach (KantorPerwakilan::query()->get() as $kantor) {
            $map[mb_strtolower(trim((string) $kantor->kode))] = $kantor;
            $map[mb_strtolower(trim((string) $kantor->nama))] = $kantor;
            $short = preg_replace('/^kp\s+/i', '', (string) $kantor->nama);
            $map[mb_strtolower(trim((string) $short))] = $kantor;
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
