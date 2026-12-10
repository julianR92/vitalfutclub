<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use RuntimeException;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        $this->exigirBaseDeDatosDePruebas($app);

        return $app;
    }

    /**
     * Varios tests usan RefreshDatabase (migrate:fresh). Si la configuración
     * apunta a la BD de trabajo (p. ej. por un config:cache) se borraría todo,
     * así que se aborta antes de que cualquier trait toque la base de datos.
     */
    protected function exigirBaseDeDatosDePruebas($app): void
    {
        $config = $app['config'];
        $conexion = $config->get('database.default');
        $base = (string) $config->get("database.connections.{$conexion}.database");

        if ($base !== ':memory:' && substr($base, -5) !== '_test') {
            throw new RuntimeException(
                "Los tests solo pueden correr contra una base de datos terminada en \"_test\" (actual: \"{$base}\"). "
                .'Revisa phpunit.xml y ejecuta "php artisan config:clear".'
            );
        }
    }
}
