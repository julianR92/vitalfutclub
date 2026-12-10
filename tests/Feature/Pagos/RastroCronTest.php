<?php

namespace Tests\Feature\Pagos;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cada comando programado deja una línea en el log `pagos` aunque no tenga
 * nada que procesar: es la constancia de que el cron corrió.
 */
class RastroCronTest extends TestCase
{
    use RefreshDatabase;

    /** @var string */
    private $archivo;

    protected function setUp(): void
    {
        parent::setUp();

        // Log `pagos` a un archivo propio de la prueba, para poder leerlo.
        $this->archivo = storage_path('logs/prueba-rastro-cron-'.uniqid().'.log');
        config(['logging.channels.pagos' => ['driver' => 'single', 'path' => $this->archivo, 'level' => 'debug']]);

        Http::fake(); // ninguna de estas ejecuciones debe llegar a la pasarela
    }

    protected function tearDown(): void
    {
        if ($this->archivo && is_file($this->archivo)) {
            @unlink($this->archivo);
        }

        parent::tearDown();
    }

    public function test_los_comandos_programados_dejan_rastro_aunque_no_haya_nada_que_hacer(): void
    {
        $this->artisan('suscripciones:cobrar')->assertExitCode(0);
        $this->artisan('suscripciones:avisos')->assertExitCode(0);
        $this->artisan('pagos:sonda')->assertExitCode(0);

        $this->assertFileExists($this->archivo);
        $log = file_get_contents($this->archivo);
        $hoy = Carbon::today()->toDateString();

        $this->assertStringContainsString("[suscripciones:cobrar] {$hoy} | cobros: 0", $log);
        $this->assertStringContainsString("[suscripciones:avisos] {$hoy} | avisos de próximo cobro: 0 | tarjetas por vencer: 0", $log);
        $this->assertStringContainsString('[pagos:sonda] órdenes revisadas: 0 (finalizadas: 0) | cobros en proceso: 0 (resueltos: 0) | tokens dados de baja: 0', $log);

        Http::assertNothingSent();
    }
}
