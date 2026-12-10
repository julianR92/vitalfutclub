<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            // La landing usa un único usuario de servicio: el límite se cuenta
            // por usuario + IP para que un visitante no agote el cupo de todos.
            return Limit::perMinute(60)->by((optional($request->user())->id ?: 'anon').'|'.$request->ip());
        });

        // --- Checkout en línea: límites propios por IP (y por documento) ---

        // Consulta de documento: bajo para dificultar la enumeración de cédulas.
        RateLimiter::for('checkout-cliente', function (Request $request) {
            return Limit::perMinute(10)->by('checkout-cliente|'.$request->ip());
        });

        // Creación de órdenes: cada una abre una sesión en la pasarela.
        RateLimiter::for('checkout-orden', function (Request $request) {
            $documento = preg_replace('/\D+/', '', (string) $request->input('documento'));

            return [
                Limit::perMinute(6)->by('checkout-orden|ip|'.$request->ip()),
                Limit::perMinutes(10, 5)->by('checkout-orden|doc|'.($documento ?: $request->ip())),
            ];
        });

        // Página de resultado: consulta cada pocos segundos mientras espera.
        RateLimiter::for('checkout-estado', function (Request $request) {
            return Limit::perMinute(40)->by('checkout-estado|'.$request->ip());
        });

        RateLimiter::for('webhook', function (Request $request) {
            return Limit::perMinute(120)->by('webhook|'.$request->ip());
        });
    }
}
