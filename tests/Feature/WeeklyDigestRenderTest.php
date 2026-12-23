<?php

declare(strict_types=1);

use App\Mail\WeeklyOperationsDigest;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the weekly digest renders with open flags', function (): void {
    $message = new WeeklyOperationsDigest([
        'period_start' => '01/12/2026',
        'period_end' => '08/12/2026',
        'documents_added_this_week' => 1,
        'documents_total' => 10,
        'pending_disinfestation_over_30d' => 5,
        'flags_open_by_severity' => ['warning' => 3],
    ]);

    expect($message->render())->toContain('Weekly Operations Digest')
        ->toContain('Warning');
});
