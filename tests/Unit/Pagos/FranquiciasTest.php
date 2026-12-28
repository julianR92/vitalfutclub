<?php

namespace Tests\Unit\Pagos;

use App\Models\TokenPago;
use App\Services\Pagos\Franquicias;
use PHPUnit\Framework\TestCase;

class FranquiciasTest extends TestCase
{
    public function test_el_pago_y_la_tarjeta_inscrita_muestran_el_mismo_nombre()
    {
        // Así llegan de la pasarela: "Master" en el pago, "Mastercard" en la tarjeta.
        $this->assertSame('Mastercard', Franquicias::nombre('master', 'Master'));
        $this->assertSame('Mastercard', Franquicias::nombre('master', 'Mastercard'));
        $this->assertSame('Visa', Franquicias::nombre('visa', 'Visa'));
    }

    public function test_sin_codigo_reconoce_el_nombre_de_la_pasarela()
    {
        $this->assertSame('Mastercard', Franquicias::nombre(null, 'Master'));
        $this->assertSame('Mastercard', Franquicias::nombre('', ' MASTER '));
    }

    public function test_un_medio_desconocido_conserva_el_nombre_de_la_pasarela()
    {
        $this->assertSame('PSE', Franquicias::nombre('pse', 'PSE'));
        $this->assertSame('codensa', Franquicias::nombre('codensa', null));
        $this->assertNull(Franquicias::nombre(null, null));
        $this->assertNull(Franquicias::nombre('', ' '));
    }

    public function test_la_descripcion_de_la_tarjeta_usa_el_nombre_unificado()
    {
        $token = new TokenPago(['franquicia' => 'master', 'franquicia_nombre' => 'Master', 'ultimos_digitos' => '0005']);
        $this->assertSame('Mastercard terminada en 0005', $token->descripcion);

        $sinDatos = new TokenPago();
        $this->assertSame('Tarjeta', $sinDatos->descripcion);
    }
}
