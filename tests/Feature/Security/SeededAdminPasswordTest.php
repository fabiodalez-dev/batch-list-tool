<?php

declare(strict_types=1);

use App\Models\Repository;
use App\Models\User;
use Database\Seeders\InitialDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $this->repository = Repository::factory()->create();
});

it('gives the first admin a random password, different on every installation', function () {
    $first = InitialDataSeeder::createAdmin($this->repository);
    $admin = User::where('email', InitialDataSeeder::ADMIN_EMAIL)->firstOrFail();

    expect($first)->toBeString()
        ->and(strlen((string) $first))->toBe(20)
        ->and(Hash::check((string) $first, $admin->password))->toBeTrue()
        ->and($admin->hasRole('super_admin'))->toBeTrue()
        ->and($admin->repositories()->whereKey($this->repository->id)->exists())->toBeTrue();

    $admin->forceDelete();

    expect(InitialDataSeeder::createAdmin($this->repository))->not->toBe($first);
});

it('leaves the password of an existing admin alone', function () {
    InitialDataSeeder::createAdmin($this->repository);
    $admin = User::where('email', InitialDataSeeder::ADMIN_EMAIL)->firstOrFail();
    $before = $admin->password;

    expect(InitialDataSeeder::createAdmin($this->repository))->toBeNull()
        ->and($admin->fresh()->password)->toBe($before);
});
