<?php

namespace App\Http\Controllers;

use App\Modules\Register\RegisterBook;
use App\Modules\Tenancy\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The controlled register's print page, for a signed-in QP, manager or owner (SAF-4, Q-246): each one is logged. */
final class RegisterPrintController extends Controller
{
    public function __invoke(Request $request, RegisterBook $book): Response
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        $from = self::day($request->query('from'));
        $to = self::day($request->query('to'));
        $product = $request->query('product');
        abort_if($from === null || $to === null || ($product !== null && preg_match('/^\d{1,18}$/', (string) (is_string($product) ? $product : '')) !== 1), 404);
        $productId = $product === null ? null : (int) $product;

        try {
            $entries = $book->print($user, $from, $to, $productId);
        } catch (InvalidArgumentException) {
            abort(404);
        }
        $store = DB::selectOne('select t.name, b.code from branches b join tenants t on t.id = b.tenant_id where b.id = ?', [$user->branch_id]);

        return response(view('register.print', [
            'entries' => $entries,
            'from' => $from,
            'to' => $to,
            'medicine' => $productId === null ? 'All controlled medicines' : ($book->medicines($user)[$productId] ?? '—'),
            'store' => $store,
            'printedBy' => $user->name ?? $user->email,
            'now' => Carbon::now('Asia/Karachi'),
        ])->render(), 200, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** A real Y-m-d date, or null. */
    private static function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
