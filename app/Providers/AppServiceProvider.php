<?php

namespace App\Providers;

use App\Http\Responses\PasskeyLoginResponse;
use App\Models\Cook;
use App\Models\User;
use App\Observers\CookObserver;
use App\Services\BackupSnapshots;
use App\Support\Theme;
use App\Support\WebPushResultRecorder;
use Carbon\CarbonImmutable;
use Filament\Support\Facades\FilamentColor;
use Filament\Support\Facades\FilamentView;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use NotificationChannels\WebPush\Events\NotificationFailed;
use NotificationChannels\WebPush\Events\NotificationSent;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\BackupWasSuccessful;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            \Laravel\Passkeys\Contracts\PasskeyLoginResponse::class,
            PasskeyLoginResponse::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('manage-database', fn (User $user) => $user->getKey() === config('database.admin_user_id'));

        if ($this->app->runningInConsole()) {
            $this->app->singleton(BackupSnapshots::class);
            $snapshots = $this->app->make(BackupSnapshots::class);
            Event::listen(CommandStarting::class, $snapshots->starting(...));
            Event::listen(BackupManifestWasCreated::class, $snapshots->prepare(...));
            Event::listen(BackupWasSuccessful::class, $snapshots->copied(...));
        }

        Cook::observe(CookObserver::class);

        FilamentColor::register([
            'primary' => Theme::filamentPrimary(),
        ]);

        FilamentView::spa();

        $this->registerWebPushListeners();
        $this->configureDefaults();
    }

    protected function registerWebPushListeners(): void
    {
        Event::listen(NotificationSent::class, function (): void {
            WebPushResultRecorder::notifySent();
        });

        Event::listen(NotificationFailed::class, function (NotificationFailed $event): void {
            $report = $event->report;
            $reason = $report->getReason();

            WebPushResultRecorder::notifyFailed($reason);

            Log::warning('Web push delivery failed.', [
                'endpoint' => $event->subscription->endpoint,
                'reason' => $reason,
                'expired' => $report->isSubscriptionExpired(),
                'status_code' => $report->getResponse()?->getStatusCode(),
            ]);

            if ($report->isSubscriptionExpired() || str_contains($reason, '410 Gone')) {
                $event->subscription->delete();
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
