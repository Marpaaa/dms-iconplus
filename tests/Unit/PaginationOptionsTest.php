<?php

namespace Tests\Unit;

use App\Support\PaginationOptions;
use PHPUnit\Framework\TestCase;

class PaginationOptionsTest extends TestCase
{
    public function test_it_accepts_only_the_supported_page_sizes(): void
    {
        foreach (PaginationOptions::PAGE_SIZES as $pageSize) {
            $this->assertSame($pageSize, PaginationOptions::resolve((string) $pageSize));
        }
    }

    public function test_it_uses_the_configured_default_for_unsupported_values(): void
    {
        $this->assertSame(25, PaginationOptions::resolve('20'));
        $this->assertSame(10, PaginationOptions::resolve('invalid', 10));
        $this->assertSame(50, PaginationOptions::resolve(null, 50));
    }
}
