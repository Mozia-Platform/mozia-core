<?php

namespace App\Enums;

/** Who may invoke a function. A function stores a set of these; NEVER includes unauthenticated/public.
 *  `AppUser` requires an authenticated app-user session AND the function to opt in explicitly. */
enum FunctionInvokeAuth: string
{
    case Server = 'server';       // a server/admin API key with the functions.invoke scope
    case Dashboard = 'dashboard'; // a dashboard session with the functions.invoke permission
    case AppUser = 'app_user';    // an authenticated app user (opt-in per function)

    /** @param array<int, string> $raw */
    public static function sanitize(array $raw): array
    {
        $valid = [];
        foreach ($raw as $v) {
            $case = self::tryFrom(is_string($v) ? $v : '');
            if ($case !== null) {
                $valid[$case->value] = true;
            }
        }

        // Default to server-only when nothing valid is given — never public.
        return $valid === [] ? [self::Server->value] : array_keys($valid);
    }
}
