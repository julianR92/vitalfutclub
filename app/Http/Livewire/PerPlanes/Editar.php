<?php

namespace App\Http\Livewire\PerPlanes;

use Livewire\Component;
use App\Models\PerPLanes;
use App\Models\Ingreso;
use App\Models\Factura;
use App\Models\Suscripcion;
use App\Models\User;
use App\Services\Pagos\AuditoriaPagos;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class Editar extends Component
{   
    public $titulo = 'Editar Plan';
    public $mostrarModal = 'hidden';
    public PerPLanes $perplanes;
    public $fecha_fin = '';
    public $numero_clase = '';
    public $observacion = '';

    protected $listeners = [
        'abrirModal', 
        'eliminar'       
    ];

    protected function rules()
    {
        return [
            'fecha_fin' => 'required|date|after:'.$this->perplanes->fecha_fin.'',           
            'numero_clase' => 'required|numeric|min:'.$this->perplanes->numero_clase.'',
            'observacion'=>'required'
            
        ];
    }

    
    public function updated($campo)
    {
        $this->validateOnly($campo);

    }

    public function render()
    {
        return view('livewire.per-planes.editar');
    }

    public function abrirModal(PerPLanes $perplanes){
      
         $this->mostrarModal = '';
         $this->perplanes = $perplanes;
         $this->fecha_fin = $this->perplanes->fecha_fin;
         $this->numero_clase = $this->perplanes->numero_clase;

    }

    public function cerrarModal()
    {           
        
        $this->resetExcept('perplanes');
        $this->resetErrorBag();
        $this->resetValidation();
        $this->mostrarModal = 'hidden';
    }

    public function actualizar()
    {
      $perplanes = PerPLanes::findOrFail($this->perplanes->id);
      $perplanes->fecha_fin =  $this->fecha_fin;
      $perplanes->numero_clase = $this->numero_clase;
      $perplanes->observacion =$this->observacion;
      $perplanes->save();
      $this->emit('alert', ['title' => 'Proceso exitoso!', 'text' => 'Plan Actalizado Exitosamente','icon'=>'success']);
      $this->cerrarModal();
      $this->redirectRoute('persona.detalle', ['persona'=>$this->perplanes->persona_id]);  

        
    }

    /**
     * Elimina la asignación del plan junto con su factura y sus ingresos.
     *
     * Un plan pagado por la web tiene transacciones y una orden que apuntan a
     * él: esos registros del pago se conservan y solo se desvinculan (la
     * pasarela ya cobró; borrar el plan no devuelve el dinero).
     */
    public function eliminar($id)
    {
        // El botón solo se pinta para el admin; la acción lo exige también.
        abort_unless(Auth::check() && Auth::user()->rol === User::ROL_ADMIN, 403);

        $perplanes = PerPLanes::findOrFail($id);

        // El periodo de un débito automático que sigue vigente no se borra:
        // el débito seguiría cobrando sin plan. Primero se cancela el débito.
        if ($perplanes->suscripcion_id) {
            $suscripcion = Suscripcion::find($perplanes->suscripcion_id);

            if ($suscripcion && $suscripcion->esVigente()) {
                $this->emit('alert', [
                    'title' => 'No se puede eliminar',
                    'text' => 'Este plan pertenece a un débito automático vigente. Cancele primero el débito desde el módulo Débito automático.',
                    'icon' => 'error',
                ]);

                return;
            }
        }

        $desvinculado = DB::transaction(function () use ($perplanes) {
            $id = $perplanes->id;

            $ordenes = DB::table('ordenes_pago')->where('per_plan_id', $id)->pluck('id')->all();
            $transacciones = DB::table('transacciones_pago')->where('per_plan_id', $id)->update(['per_plan_id' => null]);
            $cobros = DB::table('suscripcion_cobros')->where('per_plan_id', $id)->update(['per_plan_id' => null]);
            DB::table('ordenes_pago')->where('per_plan_id', $id)->update(['per_plan_id' => null]);

            Factura::where('per_plan_id', $id)->delete();
            Ingreso::where('per_plan_id', $id)->delete();
            $perplanes->delete();

            return ['ordenes' => $ordenes, 'transacciones' => $transacciones, 'cobros' => $cobros];
        });

        $pagadoEnLinea = $desvinculado['ordenes'] || $desvinculado['transacciones'] || $desvinculado['cobros'];

        if ($pagadoEnLinea) {
            $this->auditarEliminacion($perplanes, $desvinculado);
        }

        $this->emit('planEliminado', [
            'text' => $pagadoEnLinea
                ? 'Plan eliminado. El pago en línea sigue registrado en Pagos web; eliminar el plan no devuelve el dinero.'
                : 'Registro eliminado correctamente.',
        ]);
    }

    /** Deja rastro en pagos_auditoria de que el plan pagado en línea se eliminó a mano. */
    private function auditarEliminacion(PerPLanes $perplanes, array $desvinculado): void
    {
        $ordenId = $perplanes->orden_id ?: ($desvinculado['ordenes'][0] ?? null);

        if ($ordenId) {
            $entidad = ['orden', $ordenId];
        } elseif ($perplanes->suscripcion_id) {
            $entidad = ['suscripcion', $perplanes->suscripcion_id];
        } else {
            return;
        }

        AuditoriaPagos::contexto('admin', request()->ip());
        AuditoriaPagos::registrar($entidad[0], $entidad[1], 'plan_eliminado', null, null, [
            'per_plan_id' => $perplanes->id,
            'persona_id' => $perplanes->persona_id,
            'plan_id' => $perplanes->plan_id,
            'total_plan' => $perplanes->total_plan,
            'fecha_inicio' => (string) $perplanes->fecha_inicio,
            'fecha_fin' => (string) $perplanes->fecha_fin,
            'transacciones_desvinculadas' => $desvinculado['transacciones'],
        ]);
    }


}
