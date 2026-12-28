<?php

namespace App\Providers;

use App\Models\User;
use App\Services\FormSchema;
use App\Services\ServiceDetails;
use App\View\Composers\AdminSidebarComposer;
use App\View\Composers\AgentSidebarComposer;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('manage-gst-reminders', fn (User $user): bool => in_array(strtoupper($user->role), ['ADMIN', 'SUPER_ADMIN'], true));

        $builder = app(FormSchema::class);
        // Keep the diagnostic route available if a published form cannot be decoded.
        $forms = request()->is('admin/settings/system-health') ? [] : $builder->definitions();
        foreach ($forms as $slug => $schema) {
            $schema = $builder->state($slug)['published'] ?? $builder->intake($slug, $schema);
            if ($slug === 'itr-filing') {
                foreach ($schema['sections'] as $sectionKey => $section) {
                    foreach ($section['fields'] as $index => $field) {
                        if ($field['name'] === 'itr_year_1') {
                            $schema['sections'][$sectionKey]['fields'][$index] = $builder::years($field);
                        }
                    }
                }
            }
            config(["service_forms.$slug" => ServiceDetails::add($slug, $schema)]);
        }

        // 1. Force HTTPS on Production/UAT
        if (config('app.env') !== 'local') {
            URL::forceScheme('https');
        }

        // 2. Your existing notifications logic
        View::composer('adminlte::page', function ($view) {
            if (auth()->check() && auth()->user()->isAdmin()) {
                /** @var User $user */
                $user = auth()->user();
                $view->with('unreadNotifications', $user->unreadNotifications()->take(5)->get());
                $view->with('unreadCount', $user->unreadNotifications()->count());
            }
        });

        // Dynamic sidebar tab count badges
        View::composer('layouts.admin', AdminSidebarComposer::class);
        View::composer('layouts.agent', AgentSidebarComposer::class);

        // 3. Custom EasyTax Password Reset Email Template
        ResetPassword::toMailUsing(function (object $notifiable, string $token) {
            return (new MailMessage)
                ->subject('Reset Your EasyTax Agent Password')
                ->greeting('Hello Agent,')
                ->line('We received a request to reset the password for your EasyTax account.')
                ->action('Reset My Password', url(route('password.reset', [
                    'token' => $token,
                    'email' => $notifiable->getEmailForPasswordReset(),
                ], false)))
                ->line('If you did not request this, please ignore this email. Your account is safe.');
        });

        // 4. Implicitly grant "admin" role all permissions
        Gate::before(function ($user, $ability) {
            return $user->hasRole('admin') ? true : null;
        });

        // 5. Custom @tenant Blade directive
        Blade::if('tenant', function ($tenant) {
            return config('app.tenant') === $tenant;
        });

        // 6. Custom @b2bOnly Blade directive
        Blade::if('b2bOnly', function () {
            if (app()->environment('local')) {
                return true;
            }

            return in_array(request()->getHost(), ['uat.easytax.live', 'b2b.easytax.live']);
        });
    }
}
