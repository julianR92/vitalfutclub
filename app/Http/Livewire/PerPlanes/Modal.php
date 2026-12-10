<?php

namespace App\Http\Livewire\PerPlanes;

use Livewire\Component;
use App\Models\Plan;
use App\Models\Persona;
use App\Models\Sede;
use App\Services\Pagos\ElegibilidadService;
use App\Services\Ventas\VentaPlanService;
use Illuminate\Support\Facades\DB;

class Modal extends Component
{
    public $mostrarModal = 'hidden';
    public $titulo = 'Asignar Plan';
    public $plan_id = '';
    public $fecha_inicio = '';
    public $cantidad_plan = 1;
    public $sede_id='';
    public Persona $persona;

    protected $listeners = [
        'abrirModal',

    ];

    protected function rules()
    {
        return [
            'plan_id' => 'required|integer|exists:planes,id',
            'fecha_inicio' => 'required|date',
            'cantidad_plan' => 'required|integer|min:1|max:50',
            'sede_id'=>'required|integer|exists:sedes,id'

        ];
    }



    public function render()
    {
        return view('livewire.per-planes.modal',[
            'planes' => Plan::where('tipo_plan', 'prepago')->where('status', 1)->get(),
            'sedes'=>Sede::all()]);
    }

    public function abrirModal(Persona $persona){

        $this->mostrarModal = '';
        $this->persona = $persona;

    }

    public function cerrarModal()
    {


        $this->resetExcept('persona');
        $this->resetErrorBag();
        $this->resetValidation();
        $this->mostrarModal = 'hidden';
    }

    public function guardar(VentaPlanService $ventas, ElegibilidadService $elegibilidad)
    {
        $this->validate();

        // El formulario solo ofrece planes de pago único activos; se valida
        // también aquí porque el plan_id llega del navegador.
        $plan = Plan::where('id', $this->plan_id)
            ->where('tipo_plan', Plan::TIPO_PREPAGO)
            ->where('status', 1)
            ->first();

        if (! $plan) {
            $this->addError('plan_id', 'El plan seleccionado no está disponible para venta manual.');
            return;
        }

        $bloqueo = $elegibilidad->bloqueoPorPersona($this->persona->id);

        if ($bloqueo) {
            $this->addError('plan_id', $bloqueo['mensaje']);
            return;
        }

        $perPlan = DB::transaction(function () use ($ventas, $plan) {
            return $ventas->venderPagoUnico(
                $this->persona,
                $plan,
                (int) $this->sede_id,
                $this->fecha_inicio,
                (int) $this->cantidad_plan
            );
        });

        // Factura PDF + registro en `factura` + correo con adjuntos.
        $ventas->emitirFactura($perPlan);

        $this->emit('alert', ['title' => 'Proceso exitoso!', 'text' => 'Plan Asignado Exitosamente','icon'=>'success']);
        $this->cerrarModal();
        $this->redirectRoute('persona.detalle', ['persona'=>$this->persona->id]);
    }

    public function updated($campo)
    {
        $this->validateOnly($campo);

    }
}
