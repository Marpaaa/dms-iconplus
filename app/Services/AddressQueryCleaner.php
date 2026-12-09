<?php

namespace App\Services;

class AddressQueryCleaner
{
    private const NOISE_CODES = [
        'REEF', 'REFF', 'REF', 'AE', 'IKR', 'SMB', 'SPN', 'KLS', 'TNS', 'KK',
        'ACS', 'CJR', 'TMS',
    ];

    private const ADDRESS_MARKERS = [
        'KP', 'KAMPUNG', 'JL', 'JALAN', 'GG', 'GANG', 'BTN', 'PERUM', 'PERUMNAS',
        'PERUMHA', 'PERUMAHAN', 'BLOK', 'DS', 'DESA', 'KEC', 'KECAMATAN',
        'KAB', 'KABUPATEN', 'RT', 'RW', 'KOMPLEK', 'VILLA', 'REGENCY', 'GRIYA',
    ];

    public static function clean(?string $address, array $wilayahParts = []): string
    {
        $address = trim((string) $address);
        $address = str_replace('_', ' ', $address);
        $address = preg_replace('/([A-Za-z])((?:KP|DS|KEC|JL)\.)/u', '$1 $2', $address) ?? $address;
        $address = preg_replace('/([A-Za-z])((?:RT|RW)\s*\d)/iu', '$1 $2', $address) ?? $address;
        $address = preg_replace('/(?<=[A-Za-z])\.(?=[A-Za-z])/u', ' ', $address) ?? $address;
        $address = preg_replace('/(\d)\s*\/\s*(RW\b)/iu', '$1 $2', $address) ?? $address;
        $address = preg_replace('/\b(RT\s*\d+)\s*\/\s*(\d+)\b/iu', '$1 RW $2', $address) ?? $address;

        // Alamat yang sama kadang ditulis dua kali dipisah garis miring.
        $segments = collect(explode('/', $address))
            ->map(fn ($segment) => trim(preg_replace('/\s+/u', ' ', $segment) ?? $segment))
            ->filter()
            ->unique(fn ($segment) => mb_strtoupper($segment))
            ->values();

        $hasNoiseCode = collect(self::tokens($address))->contains(
            fn ($token) => in_array(self::normalizeToken($token), self::NOISE_CODES, true)
        );

        if ($segments->count() === 1 && str_contains($address, '/')) {
            $address = $segments->first();
        } elseif ($segments->count() > 1 && $hasNoiseCode) {
            $address = $segments
                ->sortByDesc(fn ($segment) => self::segmentScore($segment))
                ->first() ?? $address;
        } elseif ($segments->count() > 1) {
            $address = $segments->implode(' ');
        }

        $tokens = self::tokens($address);

        if ($hasNoiseCode) {
            $markerIndex = collect($tokens)->search(
                fn ($token) => in_array(self::normalizeToken($token), self::ADDRESS_MARKERS, true)
            );

            if ($markerIndex !== false) {
                // Nama perumahan sering tepat sebelum kata REGENCY/GRIYA.
                if (in_array(self::normalizeToken($tokens[$markerIndex]), ['REGENCY', 'GRIYA'], true)
                    && $markerIndex > 0
                    && ! in_array(self::normalizeToken($tokens[$markerIndex - 1]), self::NOISE_CODES, true)) {
                    $markerIndex--;
                }

                $tokens = array_slice($tokens, $markerIndex);
            }
        }

        $cleanTokens = [];
        foreach ($tokens as $token) {
            $normalized = self::normalizeToken($token);

            if (in_array($normalized, self::NOISE_CODES, true)) {
                continue;
            }

            $cleanTokens[] = match ($normalized) {
                'KP' => 'Kampung',
                'DS' => 'Desa',
                'KEC' => 'Kecamatan',
                'KAB' => 'Kabupaten',
                'JL' => 'Jalan',
                'PERUM', 'PERUMHA' => 'Perumahan',
                default => trim($token, " \t\n\r\0\x0B,.;"),
            };
        }

        $cleanAddress = implode(' ', array_filter($cleanTokens));
        $cleanAddress = preg_replace('/\bRT\s*0+\b/iu', '', $cleanAddress) ?? $cleanAddress;
        $cleanAddress = preg_replace('/\bRW\s*0+\b/iu', '', $cleanAddress) ?? $cleanAddress;
        $cleanAddress = preg_replace('/\s+/u', ' ', trim($cleanAddress, " ,.;")) ?? $cleanAddress;
        $cleanAddress = self::titleCase($cleanAddress);

        $parts = collect([$cleanAddress])
            ->concat($wilayahParts)
            ->map(fn ($part) => trim((string) $part))
            ->filter()
            ->reject(function ($part, $index) use ($cleanAddress) {
                return $index > 0
                    && str_contains(mb_strtolower($cleanAddress), mb_strtolower($part));
            })
            ->unique(fn ($part) => mb_strtolower($part))
            ->values();

        return $parts->implode(', ');
    }

    private static function segmentScore(string $segment): int
    {
        $tokens = collect(self::tokens($segment))
            ->map(fn ($token) => self::normalizeToken($token));

        $markerScore = $tokens->contains(
            fn ($token) => in_array($token, self::ADDRESS_MARKERS, true)
        ) ? 100 : 0;
        $noisePenalty = $tokens->filter(
            fn ($token) => in_array($token, self::NOISE_CODES, true)
        )->count() * 10;

        return $markerScore + min($tokens->count(), 20) - $noisePenalty;
    }

    private static function tokens(string $address): array
    {
        preg_match_all('/[A-Za-z0-9]+(?:[.\-][A-Za-z0-9]+)*/u', $address, $matches);

        return $matches[0] ?? [];
    }

    private static function normalizeToken(string $token): string
    {
        return mb_strtoupper(trim($token, " \t\n\r\0\x0B,.;"));
    }

    private static function titleCase(string $address): string
    {
        $address = mb_convert_case(mb_strtolower($address), MB_CASE_TITLE, 'UTF-8');

        return str_replace(
            ['Btn', 'Rt', 'Rw', 'Perumnas'],
            ['BTN', 'RT', 'RW', 'Perumnas'],
            $address
        );
    }
}
