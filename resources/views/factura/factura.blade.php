<!DOCTYPE html>
<html lang="en">
    <head>
        <title>Factura Vital Fut</title>
        {{-- <link href="{{asset('css/bootstrap.css')}} " rel="stylesheet" type="text/css"> --}}
        <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
        <meta name='viewport' content='width=device-width, initial-scale=1'>
        {{-- {{-- <link href="{{asset('css/bootstrap.css')}} " rel="stylesheet" type="text/css"> --}}
        <link rel="stylesheet" href="{{ public_path('vendor/invoices/bootstrap.min.css') }}">

        <style type="text/css" media="screen">
            * {
                font-family: "DejaVu Sans";
            }
            @page {
      size: 8.5in 11in;
      margin: .5in;

      
    }body {
    /* background-color: #000 */
   }

   .page-break {
    page-break-after: always;
}

/* .padding {
    padding: 2rem !important
} */

.card {
    margin-bottom: 30px;
    border: none;
    -webkit-box-shadow: 0px 1px 2px 1px rgba(154, 154, 204, 0.22);
    -moz-box-shadow: 0px 1px 2px 1px rgba(154, 154, 204, 0.22);
    box-shadow: 0px 1px 2px 1px rgba(154, 154, 204, 0.22)
}

.card-header {
    background-color: #fff;
    border-bottom: 1px solid #e6e6f2
}

h3 {
    font-size: 20px
}

h5 {
    font-size: 15px;
    line-height: 26px;
    color: #3d405c;
    margin: 0px 0px 15px 0px;
    font-family: 'Circular Std Medium'
}

.text-dark {
    color: #3d405c !important
}

hr {
  height: 3px;
  background-color: #E56608;
}

.center {
  text-align: center;
  
}

.right {
  text-align: right;
}

.left {
  text-align: left;
}

/* Datos del cliente: una línea por dato, sin encimarse aunque el texto salte de línea */
.dato {
  margin-bottom: 7px;
  line-height: 1.3;
}

.tabla-items th,
.tabla-items td {
  padding: 7px 10px;
}


        </style>
    </head>

    <body oncontextmenu='return false' class='snippet-body'>
<div class="col-lg-12 col-md-12 col-sm-12 col-12 padding" style="padding-top:10px;">
<hr>
<div class="card">
<div class="card-header p-4"></div>
<a target="_blank" href="https://lobianijs.com" style="padding-top:20px!important;">
    <img  style="padding-top:30px!important;border-radius: 50%;" alt="logo" height="90" width="90" class="img-fluid rounded-circle" src="{{asset('img/logo.jpg')}}" data-holder-rendered="true" />
    </a>
    
<div style="float:right">
<h3>Factura: #{{$id}}</h3>
<p>Elaboracion: {{$hoy}}</p>


</div>


<div style="clear:both;padding-top:8px;">
    <div style="font-weight:bold;font-size:18px;">{{$empresa[0]->razon_social}}</div>
    <div style="margin-bottom:24px;">{{$empresa[0]->nit}}</div>

    <table style="width:100%;border:0;border-collapse:collapse;">
        <tr>
            <td style="width:68%;vertical-align:top;padding:0;">
                <div class="dato">Cliente: <b>{{$plan_activo[0]->nombres}} {{$plan_activo[0]->apellidos}}</b></div>
                <div class="dato">CC o Nit: <b>{{$plan_activo[0]->documento}}</b></div>
                <div class="dato">Direccion: <b>{{$plan_activo[0]->direccion}}</b></div>
                <div class="dato">Tel: <b>{{$plan_activo[0]->telefono}}</b></div>
                <div class="dato">Correo: <b>{{$plan_activo[0]->correo}}</b></div>
            </td>
            <td style="width:32%;vertical-align:top;padding:0;text-align:right;">
                <div class="dato">Inicio: <b>{{$plan_activo[0]->fecha_inicio}}</b></div>
                <div class="dato">Fin: <b>{{$plan_activo[0]->fecha_fin}}</b></div>
            </td>
        </tr>
    </table>
</div>

</div>
<div style="margin-top:18px">
<table class="tabla-items" style="border: 2px solid black; width:100%">
<thead  style="border-collapse:collapse; border: 2px solid black;" class="thead-dark">
<tr>
    <th class="center">#</th>    
    <th>Plan</th>
    <th class="right">Valor</th>
    
</tr>
</thead>
<tbody  style="border: 2px solid black;">
    @foreach($plan_activo as $plan)
<tr>
    <td class="center">{{$plan->cantidad_plan}}</td>
    
    <td class="left">{{$plan->nombre_plan}}</td>
    <td class="right">$ {{ number_format($plan->valor, 0, ',', '.') }}</td>

</tr>
@endforeach
@foreach(($lineasExtra ?? []) as $linea)
<tr>
    <td class="center">1</td>
    <td class="left">{{ $linea['descripcion'] }}</td>
    <td class="right">$ {{ number_format($linea['valor'], 0, ',', '.') }}</td>
</tr>
@endforeach



</tbody>
</table>
<div>
<table style="width:100%;border:0;margin-top:10px;">
<tbody>
    <tr>
        <td class="right" style="padding:7px 10px;">
            <strong class="text-dark">Total:</strong>&nbsp;&nbsp;&nbsp;
            <strong>$ {{ number_format($totalFactura ?? $plan_activo[0]->total_plan, 0, ',', '.') }}</strong>
        </td>
    </tr>
</tbody>
</table>
</div>
</div>
<div>
 <div style="position:relative;margin-top:26px;">
  <p><b>Contacto:</b>  314-2172666</p>
  <p style="line-height:10%;"><b>Correo:</b> vitalfutclub@gmail.com</p>
 </div>
  <div style="position:relative;margin-top:22px;">
     <hr> 
  </div>
  <div  style="position:relative;margin-top:12px;text-align:center">
    <p style="font-size:10px; font-weigth:bold;"><b>El servicio es personal e intransferible, una vez cancelado no es reembolsable ni congelable</b></p>
    <p style="font-size:14px; font-weigth:bold;"><b>#LaFelicidadSeEntrena</b></p>
  </div>
</div>
</div>
</body>

  
</html>