<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cliente del sitio web. No es un usuario del sistema: no puede iniciar sesión en el panel. */
class Customer extends Model
{
    protected $fillable = ['name', 'email', 'password', 'phone', 'accepted_terms_at', 'last_login_at'];

    protected $hidden = ['password'];

    protected $casts = ['password' => 'hashed', 'accepted_terms_at' => 'datetime', 'last_login_at' => 'datetime'];

    public function sessions()
    {
        return $this->hasMany(CustomerSession::class);
    }

    /** Lo único del cliente que sale por la API. */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
