<?php

namespace Tests\Unit\Pagos;

use App\Services\Pagos\CodigosRechazo;
use PHPUnit\Framework\TestCase;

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
}
