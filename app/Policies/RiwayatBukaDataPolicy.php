<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\RiwayatBukaData;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/** Riwayat hanya bisa dilihat, jadi hanya ada izin melihat. */
class RiwayatBukaDataPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:RiwayatBukaData');
    }

    public function view(AuthUser $authUser, RiwayatBukaData $riwayatBukaData): bool
    {
        return $authUser->can('View:RiwayatBukaData');
    }
}
