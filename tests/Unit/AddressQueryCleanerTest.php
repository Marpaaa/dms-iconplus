<?php

namespace Tests\Unit;

use App\Services\AddressQueryCleaner;
use PHPUnit\Framework\TestCase;

class AddressQueryCleanerTest extends TestCase
{
    public function test_it_removes_referral_codes_and_expands_address_abbreviations(): void
    {
        $query = AddressQueryCleaner::clean(
            'REEF ROHIM/AE FAHRI/IKR YUDI ES/SMB KP.NYALANTRANG RT 001 RW 001 DS.SINDANGSARI KEC.CILAKU',
            ['Sindangsari', 'Cilaku', 'Kabupaten Cianjur', 'Indonesia']
        );

        $this->assertSame(
            'Kampung Nyalantrang RT 001 RW 001 Desa Sindangsari Kecamatan Cilaku, Kabupaten Cianjur, Indonesia',
            $query
        );
        $this->assertStringNotContainsString('REEF', $query);
        $this->assertStringNotContainsString('FAHRI', $query);
    }

    public function test_it_keeps_housing_name_and_removes_duplicated_address(): void
    {
        $this->assertSame(
            'BTN Griya Nugratama Blok C 2 No 14, Cilaku, Kabupaten Cianjur, Indonesia',
            AddressQueryCleaner::clean(
                'REFF_HERICJR BTN GRIYA NUGRATAMA BLOK C 2 NO 14/REFF_HERICJR BTN GRIYA NUGRATAMA BLOK C 2 NO 14',
                ['Cilaku', 'Kabupaten Cianjur', 'Indonesia']
            )
        );

        $this->assertSame(
            'Gunteng Regency N2 No 16 Jalan Sunan Kalijaga RT 08 RW 14 Desa Bojong, Kabupaten Cianjur, Indonesia',
            AddressQueryCleaner::clean(
                'REFF DICKYCJR IKR NARATS AE FANNY GUNTENG REGENCY N2 NO 16 JL SUNAN KALIJAGART 08/RW 14 DS BOJONG',
                ['Kabupaten Cianjur', 'Indonesia']
            )
        );
    }
}
