<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Models\UserLoginHistory;
use Illuminate\Auth\Events\Login;

final readonly class LoginLogs
{
    /**
     * Create the event listener.
     *
     * @return void
     */
    public function __construct(
        private UserLoginHistory $userLoginHistory
    ) {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            $this->userLoginHistory->setLoginLog($event->user);
        }
    }
}
