<?php

namespace App\Services;

use App\Models\User;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InstallerPhoneAccess
{
    public const LOGIN_SESSION = 'installer_phone_login';

    public static function account(string $phone): ?User
    {
        $column = 'phone';
        foreach (['+', ' ', '-', '(', ')', '.', '/', "\u{00a0}", "\u{202f}"] as $separator) {
            $column = "REPLACE($column, '".$separator."', '')";
        }

        $matches = User::query()->where('role', 'installer')
            ->whereIn(DB::raw($column), PhoneNumber::databaseVariants($phone))
            ->limit(2)->get();

        $user = $matches->count() === 1 ? $matches->first() : null;

        return $user && self::eligible($user) && ($user->phone_verified_at || self::canLinkEmail($user))
            ? $user
            : null;
    }

    public static function eligible(User $user): bool
    {
        return $user->isInstaller() && $user->is_active
            && $user->installerProfile()->exists()
            && $user->b2bClient()->where('status', 'approved')->where('partner_type', 'installer')->exists();
    }

    public static function hasPhoneSession(Request $request): bool
    {
        $user = $request->user();
        $proof = $request->session()->get(self::LOGIN_SESSION);
        $phone = PhoneNumber::normalize($user?->phone);

        return $user && $phone && $user->phone_verified_at
            && $proof === [$user->getKey(), $phone]
            && self::eligible($user);
    }

    public static function canLinkEmail(User $user): bool
    {
        return str_ends_with(strtolower($user->email), '@profiles.kotlov.by');
    }
}
