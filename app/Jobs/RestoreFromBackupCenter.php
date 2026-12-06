<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Backup\RestoreDatabase;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs a restore confirmed on the Backup & Health page.
 *
 * Not in the web request: a production restore takes a safety snapshot, then
 * imports a dump of hundreds of MB for several minutes, well beyond the time
 * and memory a web request has on the hosting (about 64 MB). The queue worker
 * runs it from the command line and the user is told in the bell when it ends.
 */
class RestoreFromBackupCenter implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** A restore is never retried on its own: the database may be half-written. */
    public int $tries = 1;

    /** Safety snapshot plus import; the import alone took 270 s on 2026-12-04. */
    public int $timeout = 3600;

    /** One restore at a time: a second one queued meanwhile is dropped. */
    public int $uniqueFor = 3600;

    public function __construct(
        public string $disk,
        public string $path,
        public ?int $userId,
    ) {}

    public function uniqueId(): string
    {
        return 'restore';
    }

    public function handle(RestoreDatabase $restore): void
    {
        $run = $restore->restore($this->disk, $this->path, $this->userId);

        $this->notify(
            Notification::make()
                ->title('Database restored')
                ->body($run->message ?? 'The database was restored from ' . basename($this->path) . '.')
                ->success(),
        );
    }

    public function failed(?Throwable $exception): void
    {
        $this->notify(
            Notification::make()
                ->title('Restore failed')
                ->body(Str::limit(trim((string) $exception?->getMessage()) ?: 'The restore stopped before it finished.', 500))
                ->danger(),
        );
    }

    private function notify(Notification $notification): void
    {
        $user = $this->userId !== null ? User::query()->find($this->userId) : null;

        if ($user instanceof User) {
            $notification->sendToDatabase($user, isEventDispatched: true);
        }
    }
}
