<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InstitutionSetting extends Model
{
    public const SINGLETON_ID = 1;

    protected $hidden = ['logo_path'];

    protected $casts = ['logo_updated_at' => 'datetime'];

    public function logoVersion(): ?string
    {
        return $this->logo_path ? hash('sha256', $this->logo_path) : null;
    }

    protected $fillable = [
        'name', 'abbreviation', 'modular_code', 'local_code',
        'ugel', 'dre', 'address', 'phone', 'contact_email',
    ];
}
