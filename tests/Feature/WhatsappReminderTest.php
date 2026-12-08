<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class WhatsappReminderTest extends TestCase
{
    public function test_send_reminder_route_is_removed(): void
    {
        $this->assertFalse(Route::has('admin.assignments.remind'));
    }
}
