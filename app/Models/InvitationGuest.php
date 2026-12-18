<?php

namespace App\Models;

use Database\Factories\InvitationGuestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'salutation', 'slug', 'checked_in_at'])]
class InvitationGuest extends Model
{
    /** @use HasFactory<InvitationGuestFactory> */
    use HasFactory;

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['checked_in_at' => 'datetime'];
    }
}
