<?php

namespace App\Services\Pagos;

use App\Models\OrdenPago;
use App\Models\Persona;

/** Datos del pagador en el formato que espera PlacetoPayClient. */
class Pagador
{
    public static function desdePersona(Persona $persona): array
    {
        return [
            'documento' => $persona->documento,
            'tipo_documento' => self::tipoDocumento($persona->tipo_doc),
            'nombres' => $persona->nombres,
            'apellidos' => $persona->apellidos,
            'correo' => $persona->correo,
            'telefono' => $persona->telefono,
        ];
    }

    /** Persona existente o, si el cliente es nuevo, los datos de la orden. */
    public static function desdeOrden(OrdenPago $orden): array
    {
        if ($orden->persona_id && $orden->persona) {
            return self::desdePersona($orden->persona);
        }

        $datos = (array) $orden->datos_cliente;

        return [
            'documento' => $orden->documento,
            'tipo_documento' => self::tipoDocumento($orden->tipo_doc),
            'nombres' => $datos['nombres'] ?? null,
            'apellidos' => $datos['apellidos'] ?? null,
            'correo' => $datos['correo'] ?? null,
            'telefono' => $datos['telefono'] ?? null,
        ];
    }

    /** Etiqueta con la que el panel guarda el tipo de documento. */
    public static function etiquetaDocumento(?string $tipoDoc): string
    {
        $etiquetas = (array) config('pagos.etiquetas_documento', []);
        $codigo = self::tipoDocumento($tipoDoc);

        return $etiquetas[$codigo] ?? (string) $tipoDoc;
    }

    /** Código de documento de la pasarela (CC, CE, TI, PPN). */
    public static function tipoDocumento(?string $tipoDoc): string
    {
        $mapa = (array) config('pagos.tipos_documento', []);

        return $mapa[trim((string) $tipoDoc)] ?? 'CC';
    }
}
