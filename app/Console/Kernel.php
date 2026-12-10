<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     * 
     
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected $commands = [

        Commands\Revision::class,
       
        //
    ];

    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('control:diario')->dailyAt('07:00')->timezone('America/Bogota');
        // $schedule->command('revision:diaria')->dailyAt('14:58')->timezone('America/Bogota');
        // Débito automático: los cobros corren ANTES de control:diario para
        // que un plan recién renovado no se expire por fecha.
        $schedule->command('suscripciones:cobrar')->dailyAt('06:00')->timezone('America/Bogota')->withoutOverlapping(120);

        $schedule->command('control:diario')->dailyAt('07:00')->timezone('America/Bogota');

        $schedule->command('suscripciones:avisos')->dailyAt('09:00')->timezone('America/Bogota')->withoutOverlapping(60);

        // Respaldo del webhook de la pasarela (que no se reintenta).
        $schedule->command('pagos:sonda')->everyTenMinutes()->withoutOverlapping(30);
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
