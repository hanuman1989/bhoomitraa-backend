<?php

namespace App\Providers;

use App\Models\AdminUser;
use App\Models\Category;
use App\Models\Crop;
use App\Models\KnowledgeSourceAttachment;
use App\Observers\CategoryObserver;
use App\Observers\CropObserver;
use App\Observers\KnowledgeSourceAttachmentObserver;
use App\Services\SeedManager;
use App\Services\SoilProblemManager;
use App\Services\SoilTreatmentManager;
use App\Services\SowingMethodManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CategoryObserver::class);
        $this->app->singleton(SowingMethodManager::class);
        $this->app->singleton(SeedManager::class);
        $this->app->singleton(SoilProblemManager::class);
        $this->app->singleton(SoilTreatmentManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('manage-admin-users', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-categories', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-regions', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-seasons', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-activity-categories', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-system-activity-categories', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status && $user->is_super_user);
        Gate::define('manage-crop-categories', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-crops', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-seeds', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-soil-assessment-types', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-soil-problems', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('verify-soil-problems', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status && $user->is_super_user);
        Gate::define('manage-soil-problem-rules', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('verify-soil-problem-rules', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status && $user->is_super_user);
        Gate::define('manage-soil-treatments', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('verify-soil-treatments', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status && $user->is_super_user);
        Gate::define('manage-sowing-methods', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-crop-field-layouts', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-fertilizers', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('manage-crop-ai-diagnosis', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status && $user->is_super_user);
        Gate::define('manage-knowledge-sources', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status);
        Gate::define('review-knowledge-sources', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status && $user->is_super_user);
        Gate::define('verify-fertilizer-recommendations', fn (Authenticatable $user): bool => $user instanceof AdminUser && $user->status && $user->is_super_user);

        Category::observe(CategoryObserver::class);
        Crop::observe(CropObserver::class);
        KnowledgeSourceAttachment::observe(KnowledgeSourceAttachmentObserver::class);
        Event::listen(TransactionCommitted::class, [CategoryObserver::class, 'committed']);
        Event::listen(TransactionRolledBack::class, [CategoryObserver::class, 'rolledBack']);
        Event::listen(TransactionCommitted::class, [SowingMethodManager::class, 'committed']);
        Event::listen(TransactionRolledBack::class, [SowingMethodManager::class, 'rolledBack']);
        Event::listen(TransactionCommitted::class, [SeedManager::class, 'committed']);
        Event::listen(TransactionRolledBack::class, [SeedManager::class, 'rolledBack']);
        Event::listen(TransactionCommitted::class, [SoilProblemManager::class, 'committed']);
        Event::listen(TransactionRolledBack::class, [SoilProblemManager::class, 'rolledBack']);
        Event::listen(TransactionCommitted::class, [SoilTreatmentManager::class, 'committed']);
        Event::listen(TransactionRolledBack::class, [SoilTreatmentManager::class, 'rolledBack']);

        RateLimiter::for('login', function (Request $request): array {
            $identifier = $request->input($request->routeIs('account.login') ? 'login' : 'email');
            $identifier = is_string($identifier) ? Str::lower($identifier) : '';

            return [
                Limit::perMinute(30)->by('login-ip:'.$request->ip()),
                Limit::perMinute(5)->by($request->path().'|'.$identifier.'|'.$request->ip()),
            ];
        });

        RateLimiter::for('account-register', fn (Request $request): Limit => Limit::perMinute(5)->by('account-register:'.$request->ip()));

        // Creating and updating a Soil Report, on both route prefixes, share one budget per farmer.
        RateLimiter::for('soil-report', fn (Request $request): Limit => Limit::perMinute(6)
            ->by('soil-report:'.($request->user('user')?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('account-password', function (Request $request): array {
            $email = $request->input('email');
            $identifier = is_string($email) ? Str::lower(trim($email)) : '';

            return [
                Limit::perMinute(30)->by('account-password-ip:'.$request->ip()),
                Limit::perMinute(5)->by($request->path().'|'.hash('sha256', $identifier).'|'.$request->ip()),
            ];
        });
    }
}
