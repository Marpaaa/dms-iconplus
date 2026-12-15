<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class PaOrder extends Model
{
    use HasFactory;

    protected bool $allowStatusCorrection = false;

    protected static function booted(): void
    {
        static::updating(function (PaOrder $paOrder): void {
            if (! $paOrder->isDirty('current_status') || $paOrder->allowStatusCorrection) {
                return;
            }

            $fromStatus = (string) $paOrder->getOriginal('current_status');
            $toStatus = (string) $paOrder->current_status;
            $qcStatus = $fromStatus === self::STATUS_DONE
                && \in_array($toStatus, [self::QC_STATUS_PASSED, self::QC_STATUS_REJECTED], true)
                    ? (string) $paOrder->getAttribute('qc_status')
                    : (string) $paOrder->getOriginal('qc_status');

            if (! self::canTransitionFromTo($fromStatus, $toStatus, $qcStatus)) {
                throw ValidationException::withMessages([
                    'current_status' => "Transisi status PA dari {$fromStatus} ke {$toStatus} tidak diizinkan.",
                ]);
            }
        });
    }

    // Nama tabel tidak mengikuti konvensi jamak default Eloquent
    protected $table = 'pa_orders';

    protected $fillable = [
        'pa_number', 'customer_id', 'id_pln', 'id_pln_confirmed', 'customer_name', 'contact_phone', 'address',
        'latitude', 'longitude', 'geocode_status', 'geocode_error',
        'region_id', 'wilayah', 'kecamatan', 'kelurahan', 'kantor_perwakilan_id', 'pa_date', 'kategori_pa',
        'current_status', 'current_officer_id', 'assigned_date', 'started_at',
        'completed_at', 'kendala_reason_id', 'notes', 'qc_status',
        'qc_reject_reason_id', 'qc_note', 'bast_document_id', 'payment_status',
        'serial_number_ont', 'sn_ont_readable', 'kabel_panjang_meter', 'kwh_status', 'kwh_note', 'close_icrm_step',
        'kondisi_ont', 'adaptor', 'qc_checklist', 'qc_reject_details',
    ];

    protected $casts = [
        'pa_date' => 'date',
        'assigned_date' => 'date',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'qc_checklist' => 'array',
        'qc_reject_details' => 'array',
        'sn_ont_readable' => 'boolean',
        'id_pln_confirmed' => 'boolean',
        'kabel_panjang_meter' => 'decimal:2',
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    // Nilai current_status mengikuti enum di migration
    public const STATUS_UNASSIGNED = 'UNASSIGNED';
    public const STATUS_ASSIGNED = 'ASSIGNED';
    public const STATUS_ON_PROGRESS = 'ON_PROGRESS';
    public const STATUS_DONE = 'DONE';
    public const STATUS_KENDALA = 'KENDALA';
    public const STATUS_CLOSE_ICRM = 'CLOSE_ICRM';

    public const GEOCODE_STATUS_OK = 'OK';

    public const KATEGORI_ALL = 'All';
    public const KATEGORI_PRIORITAS = 'Prioritas';

    /** Alasan kendala yang membuat status tampil menjadi Anomali. */
    public const ANOMALI_KENDALA_LABELS = [
        'Perangkat hilang',
        'Perangkat sudah diambil oknum',
    ];

    public static function normalizeKategoriPa(?string $value): string
    {
        return mb_strtolower(trim((string) $value)) === 'prioritas'
            ? self::KATEGORI_PRIORITAS
            : self::KATEGORI_ALL;
    }

    /**
     * Status ringkas untuk Master Data PA: Anomali, Done, atau
     * On Progress (semua PA yang masih open).
     */
    public function getDisplayStatusAttribute(): string
    {
        if ($this->current_status === self::STATUS_DONE) {
            return 'Done';
        }

        if ($this->current_status === self::STATUS_KENDALA
            && ($this->kendala_reason_id === null
                || in_array($this->kendalaReason?->label, self::ANOMALI_KENDALA_LABELS, true))) {
            return 'Anomali';
        }

        return 'On Progress';
    }

    public const QC_STATUS_PENDING = 'PENDING';
    public const QC_STATUS_PASSED = 'PASSED';
    public const QC_STATUS_REJECTED = 'REJECTED';

    public const BLUEPRINT_STATUS_PENDING_QC = 'PENDING_QC';
    public const BLUEPRINT_STATUS_BAST_ISSUED = 'BAST_ISSUED';
    public const BLUEPRINT_STATUS_BAST_VOID = 'BAST_VOID';
    public const BLUEPRINT_STATUS_PAID = 'PAID';

    public static function blueprintStatusOptions(): array
    {
        return [
            self::STATUS_UNASSIGNED => 'Menunggu penugasan',
            self::STATUS_ASSIGNED => 'Ditugaskan',
            self::STATUS_ON_PROGRESS => 'Sedang dikerjakan',
            self::STATUS_DONE => 'Selesai kerja lapangan',
            self::STATUS_KENDALA => 'Kendala',
            self::STATUS_CLOSE_ICRM => 'Close',
            self::BLUEPRINT_STATUS_PENDING_QC => 'Menunggu QC',
            self::QC_STATUS_PASSED => 'Lulus QC',
            self::QC_STATUS_REJECTED => 'Ditolak QC',
            self::BLUEPRINT_STATUS_BAST_ISSUED => 'BAST diterbitkan',
            self::BLUEPRINT_STATUS_BAST_VOID => 'BAST dibatalkan',
            self::BLUEPRINT_STATUS_PAID => 'Lunas / dibayar',
        ];
    }

    public static function canTransitionFromTo(string $fromStatus, string $toStatus, ?string $qcStatus = null): bool
    {
        if ($fromStatus === $toStatus) {
            return true;
        }

        $allowed = [
            self::STATUS_UNASSIGNED => [self::STATUS_ASSIGNED],
            self::STATUS_ASSIGNED => [self::STATUS_ON_PROGRESS, self::STATUS_KENDALA, self::STATUS_UNASSIGNED],
            self::STATUS_ON_PROGRESS => [self::STATUS_DONE, self::STATUS_KENDALA, self::STATUS_CLOSE_ICRM, self::BLUEPRINT_STATUS_PENDING_QC],
            self::STATUS_DONE => [
                self::BLUEPRINT_STATUS_PENDING_QC,
                self::STATUS_KENDALA,
                self::QC_STATUS_PASSED,
                self::QC_STATUS_REJECTED,
                self::BLUEPRINT_STATUS_BAST_ISSUED,
            ],
            self::STATUS_KENDALA => [self::STATUS_UNASSIGNED, self::STATUS_ASSIGNED, self::STATUS_ON_PROGRESS],
            self::STATUS_CLOSE_ICRM => [self::BLUEPRINT_STATUS_PENDING_QC],
            self::BLUEPRINT_STATUS_PENDING_QC => [self::QC_STATUS_PASSED, self::QC_STATUS_REJECTED],
            self::QC_STATUS_REJECTED => [self::STATUS_ASSIGNED, self::STATUS_ON_PROGRESS, self::STATUS_UNASSIGNED],
            self::QC_STATUS_PASSED => [self::BLUEPRINT_STATUS_BAST_ISSUED],
            self::BLUEPRINT_STATUS_BAST_ISSUED => [self::BLUEPRINT_STATUS_PAID, self::BLUEPRINT_STATUS_BAST_VOID],
            self::BLUEPRINT_STATUS_BAST_VOID => [self::BLUEPRINT_STATUS_BAST_ISSUED],
            self::BLUEPRINT_STATUS_PAID => [],
        ];

        if ($fromStatus === self::STATUS_DONE && $toStatus === self::BLUEPRINT_STATUS_BAST_ISSUED) {
            return $qcStatus === self::QC_STATUS_PASSED;
        }

        if ($fromStatus === self::STATUS_DONE && $toStatus === self::QC_STATUS_PASSED) {
            return $qcStatus === self::QC_STATUS_PASSED;
        }

        if ($fromStatus === self::STATUS_DONE && $toStatus === self::QC_STATUS_REJECTED) {
            return $qcStatus === self::QC_STATUS_REJECTED;
        }

        return in_array($toStatus, $allowed[$fromStatus] ?? [], true);
    }

    public function correctStatus(array $attributes): bool
    {
        $this->allowStatusCorrection = true;

        try {
            return $this->update($attributes);
        } finally {
            $this->allowStatusCorrection = false;
        }
    }

    public static function blueprintQcCategories(): array
    {
        return [
            'A' => [
                'label' => 'K3 awal',
                'step' => 1,
                'checks' => ['k3_awal' => 'K3 awal'],
                'reasons' => [
                    'a_apd_tidak_lengkap' => 'APD tidak lengkap',
                    'a_foto_k3_harus_lengkap' => 'Foto K3 harus lengkap Helm hingga sepatu',
                ],
            ],
            'B' => [
                'label' => 'ONT',
                'step' => 2,
                'checks' => ['ont' => 'ONT'],
                'reasons' => [
                    'b_ont_tidak_sesuai' => 'ONT tidak sesuai',
                    'b_tidak_ada_foto_ont' => 'Tidak ada foto ONT',
                ],
            ],
            'C' => [
                'label' => 'Kabel dan jaringan',
                'step' => 3,
                'checks' => ['kabel' => 'Kabel dan jaringan'],
                'reasons' => [
                    'c_panjang_tidak_sesuai' => 'Panjang tidak sesuai',
                    'c_tidak_ada_foto_fat' => 'Tidak ada foto FAT',
                ],
            ],
            'D' => [
                'label' => 'KWH',
                'step' => 4,
                'checks' => ['kwh' => 'KWH'],
                'reasons' => [
                    'd_tidak_ada_foto_kwh' => 'Tidak ada foto KWH',
                ],
            ],
            'E' => [
                'label' => 'K3 akhir',
                'step' => 5,
                'checks' => ['k3_akhir' => 'K3 akhir'],
                'reasons' => [
                    'e_apd_tidak_lengkap' => 'APD tidak lengkap',
                    'e_foto_k3_harus_lengkap' => 'Foto K3 harus lengkap Helm hingga sepatu',
                ],
            ],
            'F' => [
                'label' => 'BA Pengambilan',
                'step' => 6,
                'checks' => ['ba_pengambilan' => 'BA Pengambilan'],
                'reasons' => [
                    'f_tidak_ada_ba_pengambilan' => 'Tidak ada BA pengambilan perangkat',
                    'f_ba_tidak_sesuai' => 'BA tidak sesuai',
                ],
            ],
        ];
    }

    public static function blueprintQcChecklist(): array
    {
        $checklist = [];

        foreach (self::blueprintQcCategories() as $details) {
            foreach ($details['checks'] as $key => $label) {
                $checklist[$key] = $label;
            }
        }

        return $checklist;
    }

    public static function normalizeQcChecklist(?array $input): array
    {
        $defaults = array_fill_keys(array_keys(self::blueprintQcChecklist()), false);

        if (! is_array($input)) {
            return $defaults;
        }

        foreach ($defaults as $key => $value) {
            $defaults[$key] = filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        // Checklist lama punya item ONT depan/SN dan ID PLN/KWH terpisah.
        if (! array_key_exists('ont', $input) && (array_key_exists('ont_depan', $input) || array_key_exists('sn_ont', $input))) {
            $defaults['ont'] = filter_var($input['ont_depan'] ?? true, FILTER_VALIDATE_BOOLEAN)
                && filter_var($input['sn_ont'] ?? true, FILTER_VALIDATE_BOOLEAN);
        }
        if (! array_key_exists('kwh', $input) && array_key_exists('id_pln_kwh', $input)) {
            $defaults['kwh'] = filter_var($input['id_pln_kwh'], FILTER_VALIDATE_BOOLEAN);
        }

        return $defaults;
    }

    /** @return array<int, string> */
    public function failedQcCategories(): array
    {
        $details = is_array($this->qc_reject_details) ? $this->qc_reject_details : [];
        $failed = array_values(array_intersect(
            array_keys(self::blueprintQcCategories()),
            array_map('strval', $details['failed_categories'] ?? [])
        ));

        if ($failed !== []) {
            return $failed;
        }

        $checklist = self::normalizeQcChecklist(is_array($this->qc_checklist) ? $this->qc_checklist : null);
        foreach (self::blueprintQcCategories() as $category => $categoryDetails) {
            foreach (array_keys($categoryDetails['checks']) as $key) {
                if (! ($checklist[$key] ?? false)) {
                    $failed[] = $category;
                }
            }
        }

        return array_values(array_unique($failed));
    }

    /** @return array<int, int> */
    public function qcRevisionSteps(): array
    {
        return collect($this->failedQcCategories())
            ->map(fn ($category) => self::blueprintQcCategories()[$category]['step'])
            ->values()
            ->all();
    }

    /** @return array<int, int> */
    public function revisedQcSteps(): array
    {
        $details = is_array($this->qc_reject_details) ? $this->qc_reject_details : [];

        return array_values(array_map('intval', $details['revised_steps'] ?? []));
    }

    public function isQcRevision(): bool
    {
        return $this->qc_status === self::QC_STATUS_REJECTED
            && $this->failedQcCategories() !== [];
    }

    public function qcChecklistPassed(): bool
    {
        $checklist = $this->qc_checklist ?? [];

        foreach (self::blueprintQcChecklist() as $key => $label) {
            if (! ($checklist[$key] ?? false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Bukti foto wajib dari alur penyelesaian tugas petugas
     * (Petugas\TaskController::stepEvidence): tiap langkah wajib
     * mengunggah foto sebelum lanjut.
     *
     * @return array<string, string> type evidence => label
     */
    public static function requiredEvidenceLabels(): array
    {
        return [
            'k3_awal' => 'Foto K3 awal',
            'ont_belakang_sn' => 'Foto ONT belakang (SN)',
            'fat_terdekat' => 'Foto kabel/jaringan',
            'k3_akhir' => 'Foto K3 akhir',
            'ba_pengambilan_perangkat' => 'BA Pengambilan Perangkat',
            'kwh_meter' => 'Foto KWH meter',
        ];
    }

    /**
     * Foto wajib yang belum ada evidencenya di PA ini.
     * Foto KWH meter hanya wajib kalau kwh_status = ADA.
     *
     * @return array<string, string> type evidence => label
     */
    public function missingRequiredEvidence(): array
    {
        $types = $this->evidences()->pluck('type')->all();
        $missing = [];

        foreach (self::requiredEvidenceLabels() as $type => $label) {
            if ($type === 'kwh_meter' && $this->kwh_status !== 'ADA') {
                continue;
            }

            if (! in_array($type, $types, true)) {
                $missing[$type] = $label;
            }
        }

        return $missing;
    }

    /**
     * Pecah teks wilayah menjadi kabupaten/kecamatan/kelurahan.
     * Data lama/import sering menyimpan ketiganya dalam satu kolom,
     * misalnya "Sukabumi, Simpenan, Cidadap". Kolom kecamatan dan
     * kelurahan yang terisi eksplisit tetap menang atas hasil pecahan.
     *
     * @return array{kabupaten: ?string, kecamatan: ?string, kelurahan: ?string}
     */
    public static function parseWilayahParts(?string $wilayah, ?string $kecamatan = null, ?string $kelurahan = null): array
    {
        $segments = collect(explode(',', (string) $wilayah))
            ->map(fn ($segment) => trim($segment))
            ->map(fn ($segment) => $segment === '-' ? '' : $segment)
            ->filter()
            ->values();

        return [
            'kabupaten' => $segments->get(0),
            'kecamatan' => filled($kecamatan) ? trim((string) $kecamatan) : $segments->get(1),
            'kelurahan' => filled($kelurahan)
                ? trim((string) $kelurahan)
                : ($segments->count() > 2 ? $segments->slice(2)->implode(', ') : null),
        ];
    }

    /**
     * Normalisasi input/import wilayah. Kalau kolom WILAYAH berisi
     * "Kabupaten, Kecamatan, Kelurahan", ketiganya disimpan terpisah.
     *
     * @return array{wilayah: ?string, kecamatan: ?string, kelurahan: ?string}
     */
    public static function normalizeWilayahInput(?string $wilayah, ?string $kecamatan = null, ?string $kelurahan = null): array
    {
        $parts = self::parseWilayahParts($wilayah, $kecamatan, $kelurahan);

        return [
            'wilayah' => $parts['kabupaten'],
            'kecamatan' => $parts['kecamatan'],
            'kelurahan' => $parts['kelurahan'],
        ];
    }

    /** @return array{kabupaten: ?string, kecamatan: ?string, kelurahan: ?string} */
    public function wilayahParts(): array
    {
        $parts = self::parseWilayahParts($this->wilayah, $this->kecamatan, $this->kelurahan);

        return [
            'kabupaten' => $parts['kabupaten'] ?: $this->region?->kabupaten_kota,
            'kecamatan' => $parts['kecamatan'] ?: $this->region?->kecamatan,
            'kelurahan' => $parts['kelurahan'] ?: $this->region?->kelurahan,
        ];
    }

    public function getKabupatenDisplayAttribute(): ?string
    {
        return $this->wilayahParts()['kabupaten'];
    }

    public function getWilayahDisplayAttribute(): ?string
    {
        $parts = collect($this->wilayahParts())->filter()->unique()->values();

        return $parts->isNotEmpty() ? $parts->implode(', ') : null;
    }

    public function getKecamatanDisplayAttribute(): ?string
    {
        return $this->wilayahParts()['kecamatan'];
    }

    public function getKelurahanDisplayAttribute(): ?string
    {
        return $this->wilayahParts()['kelurahan'];
    }

    /**
     * Filter kabupaten/kecamatan/kelurahan yang memahami data lama:
     * kolom terpisah, satu kolom wilayah berisi koma, maupun relasi
     * Region lama. Nilai boleh nama lengkap dari datalist atau potongan
     * teks yang diketik admin.
     */
    public function scopeWilayahParts($query, ?string $kabupaten = null, ?string $kecamatan = null, ?string $kelurahan = null)
    {
        $clean = fn (?string $value): string => trim(str_replace(['%', '_'], '', (string) $value));
        $kabupaten = $clean($kabupaten);
        $kecamatan = $clean($kecamatan);
        $kelurahan = $clean($kelurahan);

        if ($kabupaten !== '') {
            $query->where(function ($query) use ($kabupaten) {
                $query->where('wilayah', 'like', $kabupaten . '%')
                    ->orWhere('wilayah', 'like', '%' . $kabupaten . ',%')
                    ->orWhere(function ($query) use ($kabupaten) {
                        $query->where('wilayah', 'like', '%' . $kabupaten)
                            ->where('wilayah', 'not like', '%,%');
                    })
                    ->orWhere(function ($query) use ($kabupaten) {
                        $query->whereNull('wilayah')
                            ->whereHas('region', fn ($regionQuery) => $regionQuery
                                ->where('kabupaten_kota', 'like', '%' . $kabupaten . '%'));
                    });
            });
        }

        if ($kecamatan !== '') {
            $query->where(function ($query) use ($kecamatan) {
                $query->where('kecamatan', 'like', '%' . $kecamatan . '%')
                    ->orWhere(function ($query) use ($kecamatan) {
                        $query->whereNull('kecamatan')
                            ->where(function ($query) use ($kecamatan) {
                                $query->where('wilayah', 'like', '%, %' . $kecamatan . '%,%')
                                    ->orWhere('wilayah', 'like', '%, %' . $kecamatan);
                            });
                    })
                    ->orWhere(function ($query) use ($kecamatan) {
                        $query->whereNull('kecamatan')
                            ->where(function ($query) {
                                $query->whereNull('wilayah')->orWhere('wilayah', 'not like', '%,%');
                            })
                            ->whereHas('region', fn ($regionQuery) => $regionQuery
                                ->where('kecamatan', 'like', '%' . $kecamatan . '%'));
                    });
            });
        }

        if ($kelurahan !== '') {
            $query->where(function ($query) use ($kelurahan) {
                $query->where('kelurahan', 'like', '%' . $kelurahan . '%')
                    ->orWhere(function ($query) use ($kelurahan) {
                        $query->whereNull('kelurahan')
                            ->where('wilayah', 'like', '%, %, %' . $kelurahan . '%');
                    })
                    ->orWhere(function ($query) use ($kelurahan) {
                        $query->whereNull('kelurahan')
                            ->where(function ($query) {
                                $query->whereNull('wilayah')->orWhere('wilayah', 'not like', '%,%,%');
                            })
                            ->whereHas('region', fn ($regionQuery) => $regionQuery
                                ->where('kelurahan', 'like', '%' . $kelurahan . '%'));
                    });
            });
        }

        return $query;
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function kantorPerwakilan(): BelongsTo
    {
        return $this->belongsTo(KantorPerwakilan::class, 'kantor_perwakilan_id');
    }

    public function currentOfficer(): BelongsTo
    {
        return $this->belongsTo(Officer::class, 'current_officer_id');
    }

    public function kendalaReason(): BelongsTo
    {
        return $this->belongsTo(KendalaReason::class);
    }


    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class, 'pa_id');
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(StatusLog::class, 'pa_id');
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(Evidence::class, 'pa_id');
    }

    public function bastDocument()
    {
        return $this->belongsTo(BastDocument::class, 'bast_document_id');
    }

    public function bastItems(): HasMany
    {
        return $this->hasMany(BastItem::class, 'pa_id');
    }

    public function paymentItems(): HasMany
    {
        return $this->hasMany(PaymentItem::class, 'pa_id');
    }

    public function qcRejectReason()
    {
        return $this->belongsTo(QcRejectReason::class, 'qc_reject_reason_id');
    }

    // Aging petugas: lama PA dipegang petugas sekarang, dihitung dari
    // assigned_date (bukan pa_date). PA belum ditugaskan aging-nya 0 dan
    // tidak dimasukkan ke Laporan Aging.
    public function getAgingAttribute(): int
    {
        if (! $this->current_officer_id || ! $this->assigned_date) {
            return 0;
        }

        $end = $this->completed_at ?? now();

        return max(0, (int) $this->assigned_date->diffInDays($end));
    }

    // Perhitungan warna/prioritas aging (hijau/kuning/oranye/merah) sengaja
    // TIDAK ditaruh di sini — itu tanggung jawab App\Services\AgingCalculator
    // supaya ambang batasnya (dari tabel sla_settings) gampang diubah tanpa
    // menyentuh model. Model cukup menyediakan angka mentah lewat $aging.

    public function isOverSla(int $slaDays): bool
    {
        return $this->current_status !== self::STATUS_DONE && $this->aging > $slaDays;
    }

    public function scopeStatus($query, string $status)
    {
        return $query->where('current_status', $status);
    }

    public function scopeUnresolved($query)
    {
        return $query->whereNotIn('current_status', [self::STATUS_DONE]);
    }

    public function scopeInRegion($query, int $regionId)
    {
        return $query->where('region_id', $regionId);
    }

    public function scopeAssignedTo($query, int $officerId)
    {
        return $query->where('current_officer_id', $officerId);
    }

    // PA yang sudah lewat sekian hari sejak pa_date dan belum DONE — dasar untuk FR-14/FR-15
    public function scopeOlderThan($query, int $days)
    {
        return $query->where('pa_date', '<=', now()->subDays($days))
            ->whereNotIn('current_status', [self::STATUS_DONE]);
    }
}
