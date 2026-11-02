<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Department extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
    ];

    public function setNameAttribute(string $value): void
    {
        $this->attributes['name'] = $value;

        if (blank($this->attributes['slug'] ?? null)) {
            $this->attributes['slug'] = Str::slug($value, '_');
        }
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function serviceRequests(): HasMany
    {
        return $this->hasMany(ServiceRequest::class, 'current_department_id');
    }
}
