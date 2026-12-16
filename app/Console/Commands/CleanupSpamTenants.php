<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class CleanupSpamTenants extends Command
{
    protected $signature = 'organisations:cleanup-spam {--tenant=* : Explicit reviewed tenant IDs} {--execute : Delete eligible tenants after encrypted backup} {--backup-disk= : Private backup disk (defaults to the upload disk)}';

    protected $description = 'Dry-run reviewed empty spam tenants; execution requires an encrypted recoverable backup';

    public function handle(): int
    {
        $ids = array_values(array_unique($this->option('tenant')));
        if ($ids === [] || count($ids) > 100) {
            $this->error('Supply between 1 and 100 explicitly reviewed tenant IDs.');

            return self::FAILURE;
        }
        $result = DB::connection('landlord')->transaction(function () use ($ids): array {
            $db = DB::connection('landlord');
            $tenants = Tenant::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $columns = $db->select("select distinct table_name, column_name from information_schema.columns where table_schema='public' and column_name ~ '(^|_)tenant_id$'
                union select rel.relname, att.attname from pg_constraint c
                join pg_class rel on rel.oid=c.conrelid
                join pg_namespace ns on ns.oid=rel.relnamespace
                cross join lateral unnest(c.conkey) as k(attnum)
                join pg_attribute att on att.attrelid=rel.oid and att.attnum=k.attnum
                where c.contype='f' and ns.nspname='public' and c.confrelid='public.tenants'::regclass");
            $baseline = ['users', 'tenant_user', 'model_has_roles', 'model_has_permissions', 'usage_events', 'usage_rollups'];
            $eligible = [];
            $skipped = [];
            $snapshot = [];
            foreach ($tenants as $tenant) {
                $users = $tenant->allUsers()->orderBy('users.id')->lockForUpdate()->get();
                if (! preg_match('/^[a-z0-9]{6}$/', $tenant->name) || ! preg_match('/^[a-z0-9]{6}$/', $tenant->slug)
                    || $tenant->isolation_mode !== 'shared' || $tenant->logo || $users->count() !== 1) {
                    $skipped[] = $tenant->id;

                    continue;
                }
                $owner = $users->sole();
                if ($owner->hasVerifiedEmail() || (string) $owner->tenant_id !== (string) $tenant->id
                    || $owner->allTenants()->count() !== 1 || $owner->isGlobalSuperAdmin()
                    || $db->table('model_has_roles')->where('model_id', $owner->id)->where('model_type', User::class)->whereNull('tenant_id')->exists()) {
                    $skipped[] = $tenant->id;

                    continue;
                }
                $rows = [];
                $hasActivity = false;
                foreach ($columns as $column) {
                    $records = $db->table($column->table_name)->where($column->column_name, $tenant->id)->get()->all();
                    if ($records !== []) {
                        $rows[$column->table_name.':'.$column->column_name] = $records;
                        if (! in_array($column->table_name, $baseline, true) || $column->column_name !== 'tenant_id') {
                            $hasActivity = true;
                        }
                    }
                }
                if ($hasActivity) {
                    $skipped[] = $tenant->id;

                    continue;
                }
                $eligible[] = $tenant->id;
                $snapshot[$tenant->id] = ['tenant' => $tenant->getRawOriginal(), 'related' => $rows];
            }
            $backup = null;
            if ($this->option('execute') && $eligible !== []) {
                $disk = Storage::disk($this->option('backup-disk') ?: Event::uploadDisk());
                $backup = 'security-backups/signup-spam-'.now()->format('YmdHis').'-'.bin2hex(random_bytes(6)).'.json.enc';
                $ciphertext = Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR));
                if (! $disk->put($backup, $ciphertext, ['visibility' => 'private']) || $disk->get($backup) !== $ciphertext) {
                    throw new RuntimeException('Backup verification failed; no tenants were deleted.');
                }
                foreach ($eligible as $id) {
                    foreach (['usage_events', 'usage_rollups', 'model_has_roles', 'model_has_permissions'] as $table) {
                        $db->table($table)->where('tenant_id', $id)->delete();
                    }
                    $tenants->firstWhere('id', $id)->delete();
                }
            }

            return ['dry_run' => ! $this->option('execute'), 'eligible' => $eligible, 'skipped' => $skipped,
                'missing' => array_values(array_diff($ids, $tenants->modelKeys())), 'backup' => $backup];
        });
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
