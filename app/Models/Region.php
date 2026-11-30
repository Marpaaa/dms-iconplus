<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Region extends Model
{
    /**
     * Wilayah ada di dalam KP tapi entitasnya beda: wilayah hanya untuk
     * grouping PA dan petugas (kabupaten/kota, kecamatan, kelurahan) dan
     * menunjuk ke satu Kantor Perwakilan. Tidak ada lagi kolom kantor
     * (office_code, office_name, is_office, level), parent_group,
     * parent_region_id, atau koordinat di tabel ini.
     */
    protected $fillable = [
        'kabupaten_kota',
        'kecamatan',
        'kelurahan',
        'kantor_perwakilan_id',
    ];

    public function kantorPerwakilan(): BelongsTo
    {
        return $this->belongsTo(KantorPerwakilan::class, 'kantor_perwakilan_id');
    }

    public function officers(): HasMany
    {
        return $this->hasMany(Officer::class);
    }

    public function paOrders(): HasMany
    {
        return $this->hasMany(PaOrder::class);
    }
}
