<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\SchemaDumped;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Fail loudly on lazy-loading and silently-discarded attributes outside production.
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->configureRateLimiting();
        $this->configureApiDocumentation();
        $this->stripDefinersFromSchemaDumps();
    }

    /**
     * mysqldump writes DEFINER=`user`@`host` on every trigger. Loading that dump as any other
     * account (CI, another machine) needs SUPER / SET_ANY_DEFINER, so drop the clause and let
     * the triggers default to whoever loads the schema.
     */
    private function stripDefinersFromSchemaDumps(): void
    {
        Event::listen(function (SchemaDumped $event): void {
            if (! is_file($event->path)) {
                return;
            }

            $sql = (string) file_get_contents($event->path);
            $clean = preg_replace('#/\*!50017 DEFINER=`[^`]*`@`[^`]*`\*/ ?#', '', $sql);

            if ($clean !== null && $clean !== $sql) {
                file_put_contents($event->path, $clean);
            }
        });
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by(mb_strtolower((string) $request->input('login')).'|'.$request->ip()),
            Limit::perMinute(30)->by($request->ip()),
        ]);

        // Keyed on the user as well: X-Device-Id is client-supplied, so changing it alone must
        // not buy a fresh allowance.
        RateLimiter::for('sync', fn (Request $request) => [
            Limit::perMinute(60)->by('device|'.($request->user()?->id ?: $request->ip()).'|'.$request->header('X-Device-Id')),
            Limit::perMinute(120)->by('user|'.($request->user()?->id ?: $request->ip())),
        ]);
    }

    private function configureApiDocumentation(): void
    {
        Scramble::configure()
            ->routes(fn ($route): bool => str_starts_with($route->uri, 'api/v1'))
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->secure(SecurityScheme::http('bearer'));
            });
    }
}
