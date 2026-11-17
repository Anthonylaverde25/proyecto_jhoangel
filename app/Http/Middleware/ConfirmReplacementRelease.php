<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Services\ReplacementReleaseLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * A movement that takes replacement heifers to Invernada is never refused, but the user confirms it
 * first: they stop being replacement (ReplacementOnFatteningPolicy).
 *
 * Without `X-Confirm-Replacement-Release: 1` the write runs inside a transaction. When it succeeds
 * and changed a replacement heifer, it is rolled back and answered 409 with those animals, so the
 * screen shows them and sends the same request again confirmed (or cancels: nothing moved). Any
 * other answer is committed as it would have been.
 *
 * Exempt: reads, dry runs (already rolled back) and AI channels, which confirm with the user in
 * their own conversation.
 */
final class ConfirmReplacementRelease
{
    public const HEADER = 'X-Confirm-Replacement-Release';
    public const CODE = 'REPLACEMENT_RELEASE_CONFIRMATION';

    public function __construct(private readonly ReplacementReleaseLog $log)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->log->reset();

        if ($this->exempt($request)) {
            return $next($request);
        }

        $connection = DB::connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            // An exception thrown by the controller comes back here already rendered as a response.
            $response = $next($request);
        } catch (\Throwable $exception) {
            $this->rollBackTo($level);
            throw $exception;
        }

        $released = $this->log->rows();

        if ($released !== [] && $response->isSuccessful()) {
            $this->rollBackTo($level);
            $this->log->reset();

            return response()->json([
                'code' => self::CODE,
                'message' => count($released) === 1
                    ? 'Este movimiento saca a 1 animal de reposición: al pasar a Invernada deja de ser de reposición.'
                    : 'Este movimiento saca a ' . count($released) . ' animales de reposición: al pasar a Invernada dejan de ser de reposición.',
                'animals' => $released,
            ], 409);
        }

        while ($connection->transactionLevel() > $level) {
            $connection->commit();
        }

        return $response;
    }

    private function exempt(Request $request): bool
    {
        return $request->isMethodSafe()
            || $request->header(self::HEADER) === '1'
            || $request->header(DryRunTransaction::HEADER) === '1'
            || $request->attributes->get(RestrictMcpTokenScope::CONNECTION_ATTRIBUTE) !== null
            || preg_match('#(^|/)ai(-[a-z-]+)?(/|$)#', $request->path()) === 1;
    }

    private function rollBackTo(int $level): void
    {
        $connection = DB::connection();
        while ($connection->transactionLevel() > $level) {
            $connection->rollBack();
        }
    }
}
