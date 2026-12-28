<?php

namespace Tests\Unit\Pagos;

use App\Services\Pagos\CodigosRechazo;
use Tests\TestCase;

class CodigosRechazoTest extends TestCase
{
    public function test_traduce_los_codigos_mas_comunes(): void
    {
        // El sandbox devuelve el código también como mensaje.
        $this->assertSame('Fondos o cupo insuficiente en la tarjeta', CodigosRechazo::describir('51', '51'));
        $this->assertSame('La tarjeta está vencida', CodigosRechazo::describir('54', null));
        $this->assertSame('El banco no autorizó el cobro', CodigosRechazo::describir('05', 'Rechazada'));
        $this->assertSame('La tarjeta no está habilitada para compras por internet o cobros automáticos', CodigosRechazo::describir('57'));
        $this->assertSame('El código de seguridad de la tarjeta no es válido', CodigosRechazo::describir('n7'));
    }

    public function test_fraude_perdida_o_robo_no_se_le_detallan_al_cliente(): void
    {
        foreach (['04', '07', '34', '41', '43', '59'] as $codigo) {
            $mensaje = CodigosRechazo::describir($codigo, 'Stolen card');

            $this->assertSame('El banco no autorizó el cobro. Comunícate con tu banco', $mensaje);
            $this->assertStringNotContainsStringIgnoringCase('rob', $mensaje);
            $this->assertStringNotContainsStringIgnoringCase('fraude', $mensaje);
        }
    }

    public function test_codigo_desconocido_usa_el_texto_de_la_pasarela_si_explica_algo(): void
    {
        $this->assertSame('La petición ha sido cancelada por el usuario', CodigosRechazo::describir('?C', 'La petición ha sido cancelada por el usuario.'));
        $this->assertSame('El banco no autorizó el cobro (código ZZ)', CodigosRechazo::describir('ZZ', 'ZZ'));
        $this->assertSame('El banco no autorizó el cobro (código 99)', CodigosRechazo::describir('99', '99'));
        $this->assertSame('El banco no autorizó el cobro', CodigosRechazo::describir(null, null));
    }

    public function test_los_mensajes_no_terminan_en_punto_y_caben_en_la_columna(): void
    {
        foreach (CodigosRechazo::MENSAJES as $codigo => $mensaje) {
            $this->assertNotSame('.', substr($mensaje, -1), "código {$codigo}");
            $this->assertLessThanOrEqual(255, mb_strlen($mensaje));
        }
    }

    public function test_clasifica_por_codigo_los_rechazos_que_no_admiten_reintento(): void
    {
        foreach (['04', '07', '14', '15', '33', '34', '36', '41', '43', '54', '59', '62', '78'] as $codigo) {
            $this->assertTrue(CodigosRechazo::esNoRecuperable($codigo), "el código {$codigo} no admite reintento");
        }

        // Fondos insuficientes, banco sin respuesta, límite superado: se reintentan.
        foreach (['51', '05', '91', '96', '61', '65', '57', '00', null, ''] as $codigo) {
            $this->assertFalse(CodigosRechazo::esNoRecuperable($codigo), 'el código '.var_export($codigo, true).' sí admite reintento');
        }

        // La pasarela suele repetir el código como texto: eso no dice nada.
        $this->assertFalse(CodigosRechazo::esNoRecuperable('51', '51'));
    }

    /**
     * Motivos que Avalpay exige tratar como no recuperables, reconocidos por
     * el texto cuando el código no está en la lista.
     */
    public function test_clasifica_por_el_texto_de_la_pasarela_cuando_el_codigo_no_esta_en_la_lista(): void
    {
        $noRecuperables = [
            'Tarjeta vencida con orden de retención',
            'Tarjeta bloqueada o cancelada',
            'Tarjeta vencida',
            'Tarjeta robada',
            'Tarjeta inválida',
            'Tarjeta perdida',
            'Bloqueada en el archivo de tarjetas de uso restringido',
            'Tipo de tarjeta inválida',
            'Tarjeta bloqueada, retener/capturar',
            'TARJETA EXTRAVIADA',
            'Lost card, pick up',
        ];

        foreach ($noRecuperables as $texto) {
            $this->assertTrue(CodigosRechazo::esNoRecuperable('ZZ', $texto), "\"{$texto}\" no admite reintento");
            $this->assertTrue(CodigosRechazo::esNoRecuperable(null, $texto));
        }

        $recuperables = [
            'Fondos insuficientes',
            'Transacción inválida',
            'Transacción cancelada por el usuario',
            'Excede el límite de la tarjeta',
            'El banco no respondió',
            'Negada',
        ];

        foreach ($recuperables as $texto) {
            $this->assertFalse(CodigosRechazo::esNoRecuperable('ZZ', $texto), "\"{$texto}\" sí admite reintento");
        }
    }

    public function test_la_lista_de_codigos_no_recuperables_se_cambia_por_configuracion(): void
    {
        config(['pagos.rechazos_no_recuperables' => ['51', 'n7']]);

        $this->assertTrue(CodigosRechazo::esNoRecuperable('51'));
        $this->assertTrue(CodigosRechazo::esNoRecuperable('N7'));
        $this->assertFalse(CodigosRechazo::esNoRecuperable('54'), 'deja de estar en la lista');
        // El texto sigue decidiendo aunque el código no esté.
        $this->assertTrue(CodigosRechazo::esNoRecuperable('54', 'Tarjeta vencida'));
    }

    public function test_un_texto_que_revela_robo_o_perdida_no_llega_al_cliente_aunque_el_codigo_sea_desconocido(): void
    {
        $this->assertSame(CodigosRechazo::GENERICO_BANCO, CodigosRechazo::describir('ZZ', 'Tarjeta robada'));
        $this->assertSame(CodigosRechazo::GENERICO_BANCO, CodigosRechazo::describir('ZZ', 'Tarjeta perdida, retener'));
        $this->assertSame(CodigosRechazo::GENERICO_BANCO, CodigosRechazo::describir(null, 'Sospecha de fraude'));
    }
}
