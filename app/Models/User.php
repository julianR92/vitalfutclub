<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\HasMany;


class User extends Authenticatable
{
    use HasApiTokens;
    use HasFactory;
    use HasProfilePhoto;
    use Notifiable;
    use TwoFactorAuthenticatable;

     // Constantes para roles
    const ROL_ADMIN = 'admin';
    const ROL_PROFESOR = 'profesor';
    const ROL_RECEPCION = 'recepcion';
    const ROL_CLIENTE = 'cliente';
    // Usuario con el que la landing pública obtiene su token de la API. Su
    // contraseña es pública (va en el JavaScript de la landing): no entra al
    // panel ni figura en ningún `role:` de routes/web.php.
    const ROL_SERVICIO = 'servicio';

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'persona_id',
        'estado',
        'rol',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = [
        'profile_photo_url',
    ];

   //  lo nuevo 30-09-24 people
    public function people(){
        return $this->belongsTo(Persona::class, 'persona_id');
    }

     public function sedes()
     {
         return $this->belongsToMany(Sede::class, 'sede_user', 'user_id', 'sede_id');
     }

      /**
     * Relación: Un profesor tiene muchas sedes a cargo
     */
    public function canchas(): HasMany
    {
        return $this->hasMany(Sede::class, 'user_id');
    }

      /**
     * Scope: Filtrar por rol
     */
    public function scopeConRol($query, string $rol)
    {
        return $query->where('rol', $rol);
    }

    /**
     * Scope: Solo profesores
     */
    public function scopeProfesores($query)
    {
        return $query->where('rol', self::ROL_PROFESOR);
    }

    /**
     * Scope: Solo usuarios activos
     */
    public function scopeActivos($query)
    {
        return $query->where('estado', 1);
    }

    /**
     * Verificar si el usuario es profesor
     */
    public function isProfesor(): bool
    {
        return $this->rol === self::ROL_PROFESOR;
    }

    /**
     * Verificar si el usuario es admin
     */
    public function isAdmin(): bool
    {
        return $this->rol === self::ROL_ADMIN;
    }

    /** Usuario de servicio de la landing: solo API, nunca panel. */
    public function esServicio(): bool
    {
        return $this->rol === self::ROL_SERVICIO;
    }

    /**
     * Verificar si el usuario tiene sedes asignadas
     */
    public function tieneSedes(): bool
    {
        return $this->sedes()->exists();
    }

    /**
     * Obtener número de sedes a cargo
     */
    public function getNumeroSedesAttribute(): int
    {
        return $this->sedes()->count();
    }
}
