<?php

namespace App\Services\Pagos;

use App\Models\Empresa;

/**
 * Datos públicos del comercio para la landing: textos legales, página de
 * resultado y mensaje de pago pendiente.
 *
 * Única fuente: la tabla `empresa`, que administración edita en Panel →
 * "Configurar datos de la empresa" y que también usa la factura. No se
 * exponen el representante legal ni ningún dato interno.
 */
class ComercioPresenter
{
    /** @return array {razon_social, nit, direccion, telefono, correo} */
    public static function paraLanding(): array
    {
        $empresa = Empresa::query()->orderBy('id')->first();

        return [
            'razon_social' => self::texto($empresa ? $empresa->razon_social : null),
            'nit' => self::texto($empresa ? $empresa->nit : null),
            'direccion' => self::texto($empresa ? $empresa->direccion : null),
            'telefono' => self::texto($empresa ? $empresa->telefono : null),
            // Sin fila de empresa queda al menos un correo al cual escribir.
            'correo' => self::texto($empresa ? $empresa->correo : null) ?: self::texto(config('pagos.correo_admin')),
        ];
    }

    /** A dónde puede escribir o llamar el cliente por un pago. @return array {telefono, correo} */
    public static function contacto(): array
    {
        $comercio = self::paraLanding();

        return ['telefono' => $comercio['telefono'], 'correo' => $comercio['correo']];
    }

    /**
     * Mensaje de pago pendiente con la plantilla de la guía de certificación:
     * identifica la transacción (referencia y valor) y dice a dónde acudir.
     *
     * @param  array  $pago  {referencia, monto, moneda, fecha}
     */
    public static function mensajePagoPendiente(array $pago): string
    {
        $contacto = self::contacto();
        $medios = array_filter([
            $contacto['telefono'] ? 'al teléfono '.$contacto['telefono'] : null,
            $contacto['correo'] ? 'al correo '.$contacto['correo'] : null,
        ]);

        $mensaje = 'En este momento tu pago con referencia '.$pago['referencia'].' por '
            .'$ '.number_format((int) $pago['monto'], 0, ',', '.').' '.$pago['moneda']
            .' se encuentra PENDIENTE de confirmación por parte de tu entidad financiera. '
            .'Espera unos minutos y vuelve a consultar más tarde para verificar si fue confirmado; no realices un nuevo pago mientras tanto.';

        if (! empty($medios)) {
            $mensaje .= ' Si necesitas más información sobre el estado de tu operación, comunícate con nosotros '
                .implode(' o ', $medios).' y pregunta por la transacción con esa referencia.';
        }

        return $mensaje;
    }

    private static function texto($valor): ?string
    {
        $valor = trim((string) $valor);

        return $valor === '' ? null : $valor;
    }
}
