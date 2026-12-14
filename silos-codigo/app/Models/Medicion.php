<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Medicion extends Model
{
    public $timestamps = false;
    protected $table = 'mediciones_silo';
    protected $fillable = ['silo_id', 'usuario_id', 'humedad_grano_pct', 'temperatura_nucleo_c', 'medido_en'];
    protected $casts = ['humedad_grano_pct' => 'float', 'temperatura_nucleo_c' => 'float', 'medido_en' => 'datetime'];
}
