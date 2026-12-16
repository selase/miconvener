<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
});

function emptySpamTenant(bool $verified = false): Tenant
{
    $tenant = Tenant::factory()->create(['name' => 'abc123', 'slug' => 'xyz456', 'isolation_mode' => 'shared', 'logo' => null]);
    $user = User::factory()->create(['tenant_id' => $tenant->id, 'email_verified_at' => $verified ? now() : null]);
    $tenant->users()->attach($user);

    return $tenant;
}

test('spam cleanup is dry by default and execution preserves encrypted restoration evidence', function (): void {
    $tenant = emptySpamTenant();
    $this->artisan('organisations:cleanup-spam', ['--tenant' => [$tenant->id]])->assertSuccessful();
    expect($tenant->fresh())->not->toBeNull();
    $this->artisan('organisations:cleanup-spam', ['--tenant' => [$tenant->id], '--execute' => true, '--backup-disk' => 'local'])->assertSuccessful();
    expect($tenant->fresh())->toBeNull()->and(User::query()->count())->toBe(1);
    $file = collect(Storage::disk('local')->allFiles('security-backups'))->sole();
    $backup = json_decode(Crypt::decryptString(Storage::disk('local')->get($file)), true);
    expect($backup[$tenant->id]['tenant']['slug'])->toBe('xyz456');
});

test('spam cleanup refuses a verified owner or real event or shared identity', function (string $kind): void {
    $tenant = emptySpamTenant($kind === 'verified');
    if ($kind === 'event') {
        App\Models\Event::factory()->create(['tenant_id' => $tenant->id]);
    }
    if ($kind === 'shared') {
        $other = Tenant::factory()->create();
        $other->users()->attach($tenant->users()->sole());
    }
    $this->artisan('organisations:cleanup-spam', ['--tenant' => [$tenant->id], '--execute' => true, '--backup-disk' => 'local'])->assertSuccessful();
    expect($tenant->fresh())->not->toBeNull();
    expect(Storage::disk('local')->allFiles('security-backups'))->toBeEmpty();
})->with(['verified', 'event', 'shared']);

test('spam cleanup does not delete when its backup cannot be written', function (): void {
    $tenant = emptySpamTenant();
    $disk = Mockery::mock(Illuminate\Contracts\Filesystem\Filesystem::class);
    $disk->shouldReceive('put')->once()->andReturn(false);
    Storage::shouldReceive('disk')->with('broken')->andReturn($disk);
    expect(fn () => Illuminate\Support\Facades\Artisan::call('organisations:cleanup-spam', [
        '--tenant' => [$tenant->id], '--execute' => true, '--backup-disk' => 'broken',
    ]))->toThrow(RuntimeException::class, 'Backup verification failed');
    expect($tenant->fresh())->not->toBeNull();
});
