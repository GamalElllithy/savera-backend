<?php

namespace Tests\Feature\Savera;

use App\Exceptions\SaveraApiException;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\StockMovement;
use App\Services\CheckoutService;
use App\Services\OrderStateMachine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * R-04: two-connection row-lock races (PHASE 05 follow-up, 2027-01-01).
 *
 * Claim until this file actually runs on MySQL: the races are
 * "protected by design, not proven by execution". It was defined in an
 * environment with no PHP/Composer, so 0 runs are claimed here; execution
 * waits for a local PHP + MySQL 8 environment (see the delivery report's
 * localhost section).
 *
 * Why interleaved transactions instead of pcntl_fork parallelism:
 * a single PHPUnit process cannot run the two service calls truly in
 * parallel without pcntl (not available on every platform, and forked
 * children sharing the test app's PDO handles is its own hazard). The
 * deterministic interleaving below still exercises the real InnoDB row
 * locks across two separate connections to the same database:
 *
 *   1. Connection A opens a transaction and takes the exact row lock the
 *      service takes first (orders row for cancel, product_variants row
 *      for checkout) with SELECT ... FOR UPDATE.
 *   2. Connection B runs the real service (OrderStateMachine /
 *      CheckoutService) with a short innodb_lock_wait_timeout. It must
 *      BLOCK on A's lock and surface MySQL error 1205 (lock wait
 *      timeout) instead of proceeding — that blocking is the observable
 *      proof the lock is real, not a no-op. In production the timeout is
 *      the server default (~50s), so B would simply wait for A.
 *   3. A then completes the real service call inside its transaction and
 *      commits.
 *   4. B retries and must now be rejected by the domain rule
 *      (INVALID_ORDER_TRANSITION / OUT_OF_STOCK 409), with the stock
 *      invariant intact: restock exactly once / exactly one order.
 *
 * What this does NOT prove: behaviour under many truly parallel PHP-FPM
 * workers, deadlock freedom across multi-variant carts in arbitrary
 * order, or lock behaviour on any non-MySQL driver. Those need a load
 * test against the integrated app, not this file.
 *
 * Isolation: fixtures must be COMMITTED for connection B to see them, so
 * RefreshDatabase (which wraps the test in a transaction on one
 * connection) cannot be used. Committed rows in the shared test database
 * would also pollute other tests and cannot be cleaned up afterwards
 * (stock_movements is append-only by trigger; orders are restrict-FK'd
 * from it). Each test therefore creates a dedicated throwaway database
 * (<test-db>_savera_concurrency_<random>), migrates it, runs both
 * connections against THAT same database, and drops it in tearDown.
 * The test DB user needs CREATE/DROP DATABASE privilege on the test
 * server; without it the test skips with that reason stated, it does
 * not silently pass.
 */
class ConcurrencyLockTest extends TestCase
{
    use SaveraFixtures;

    private const CONN_A = 'savera_concurrency_a';

    private const CONN_B = 'savera_concurrency_b';

    private ?string $originalDefault = null;

    private ?string $dedicatedDatabase = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! app()->environment('testing')) {
            $this->markTestSkipped(
                'ConcurrencyLockTest creates/drops a throwaway database; testing environment only.'
            );
        }

        $this->originalDefault = (string) config('database.default');
        $driver = DB::connection()->getDriverName();
        if ($driver !== 'mysql') {
            // lockForUpdate() is a silent no-op on SQLite: a green run
            // there would prove nothing about row locking (R-04).
            $this->markTestSkipped(
                "ConcurrencyLockTest requires MySQL (InnoDB row locks); default connection driver is '{$driver}'. ".
                'SQLite cannot verify lockForUpdate() races — run against MySQL 8.'
            );
        }

        $baseConfig = (array) config("database.connections.{$this->originalDefault}");
        $baseDatabase = (string) ($baseConfig['database'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_]+$/', $baseDatabase)) {
            $this->markTestSkipped(
                "ConcurrencyLockTest: test database name '{$baseDatabase}' is not a plain identifier; ".
                'cannot derive a safe throwaway database name.'
            );
        }

        $this->dedicatedDatabase = $baseDatabase.'_savera_concurrency_'.Str::lower(Str::random(8));

        try {
            DB::connection()->statement(
                "CREATE DATABASE `{$this->dedicatedDatabase}`"
            );
        } catch (QueryException $e) {
            $this->dedicatedDatabase = null;
            $this->markTestSkipped(
                'ConcurrencyLockTest needs CREATE DATABASE privilege on the MySQL test server '.
                'to isolate committed fixtures in a throwaway database: '.$e->getMessage()
            );
        }

        // Two separate connections to the SAME dedicated database. Clone
        // the host test connection (host/port/credentials/charset) so no
        // credential is invented here; drop any read/write split so both
        // connections are plain single-server connections.
        foreach ([self::CONN_A, self::CONN_B] as $name) {
            $config = $baseConfig;
            unset($config['read'], $config['write'], $config['sticky']);
            $config['database'] = $this->dedicatedDatabase;
            config(["database.connections.{$name}" => $config]);
            DB::purge($name);
        }

        $this->useConnection(self::CONN_A);

        $exitCode = Artisan::call('migrate', [
            '--database' => self::CONN_A,
            '--force' => true,
        ]);
        $this->assertSame(0, $exitCode, 'migrating throwaway concurrency database failed: '.Artisan::output());

        // The migrator may have switched the default connection; pin it.
        $this->useConnection(self::CONN_A);
        $this->assertSame(
            0,
            DB::connection(self::CONN_A)->transactionLevel(),
            'fixtures must be committed for connection B to see them'
        );

        $this->setUpSavera();
    }

    protected function tearDown(): void
    {
        try {
            foreach ([self::CONN_A, self::CONN_B] as $name) {
                try {
                    $connection = DB::connection($name);
                    while ($connection->transactionLevel() > 0) {
                        $connection->rollBack();
                    }
                } catch (\Throwable) {
                    // Connection may never have been opened (skip path).
                }
                DB::purge($name);
            }

            if ($this->originalDefault !== null) {
                $this->useConnection($this->originalDefault);
            }

            if ($this->dedicatedDatabase !== null) {
                DB::connection()->statement(
                    "DROP DATABASE IF EXISTS `{$this->dedicatedDatabase}`"
                );
                $this->dedicatedDatabase = null;
            }
        } catch (\Throwable $e) {
            // Never mask the test result, but never hide a leaked database.
            fwrite(STDERR, "\nConcurrencyLockTest cleanup warning: {$e->getMessage()}\n");
        }

        parent::tearDown();
    }

    public function test_concurrent_cancels_restock_exactly_once(): void
    {
        // Committed fixture on connection A: stock 2, order of 2, stock 0.
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 2]);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 2]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint))
            ->assertCreated();
        $order = Order::query()->firstOrFail();
        $this->assertSame(0, $variant->fresh()->stock_quantity);

        // A takes the order-row lock OrderStateMachine::transition()
        // takes first, and holds it.
        DB::connection(self::CONN_A)->beginTransaction();
        $locked = DB::connection(self::CONN_A)->table('orders')
            ->where('id', $order->id)->lockForUpdate()->first();
        $this->assertNotNull($locked);
        $this->assertSame('pending_confirmation', $locked->status);

        // B's real cancel must block on A's lock (1205), not double-restock.
        $this->useConnection(self::CONN_B);
        $this->shortenLockWaitTimeout(self::CONN_B);
        $this->assertBlocksOnLock(
            fn () => app(OrderStateMachine::class)->transition(
                Order::query()->findOrFail($order->id),
                'cancelled'
            ),
            'second concurrent cancel'
        );

        // A completes the real cancel inside its transaction and commits.
        $this->useConnection(self::CONN_A);
        app(OrderStateMachine::class)->transition(
            Order::query()->findOrFail($order->id),
            'cancelled'
        );
        DB::connection(self::CONN_A)->commit();

        // B retries after the commit: domain rejection, no second restock.
        $this->useConnection(self::CONN_B);
        try {
            app(OrderStateMachine::class)->transition(
                Order::query()->findOrFail($order->id),
                'cancelled'
            );
            $this->fail('cancel after concurrent cancel committed must be refused');
        } catch (SaveraApiException $e) {
            $this->assertSame('INVALID_ORDER_TRANSITION', $e->errorCode);
            $this->assertContains($e->status, [409, 422]);
        }

        $this->useConnection(self::CONN_A);
        $this->assertSame('cancelled', Order::query()->findOrFail($order->id)->status);
        $this->assertSame(2, $variant->fresh()->stock_quantity, 'restocked exactly once, not twice');
        $returns = StockMovement::query()
            ->where('order_id', $order->id)->where('reason', 'return')->get();
        $this->assertCount(1, $returns, 'exactly one return movement');
        $this->assertSame(2, $returns->first()->delta);
        $this->assertSame(1, OrderStatusHistory::query()
            ->where('order_id', $order->id)->where('to_status', 'cancelled')->count());
    }

    public function test_concurrent_checkouts_last_unit_exactly_one_order(): void
    {
        // Committed fixture on connection A: one unit, two carts wanting it.
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 1]);
        [$cartA, $tokenA] = $this->guestCartWith([$variant->id => 1]);
        [$cartB, $tokenB] = $this->guestCartWith([$variant->id => 1]);
        $fingerprintA = $this->quoteFingerprint($cartA, $tokenA);
        $fingerprintB = $this->quoteFingerprint($cartB, $tokenB);
        $payloadB = $this->confirmPayload($cartB, $fingerprintB);

        // A takes the variant-row lock CheckoutService::confirm() takes
        // (after its own cart row) and holds it.
        DB::connection(self::CONN_A)->beginTransaction();
        $locked = DB::connection(self::CONN_A)->table('product_variants')
            ->where('id', $variant->id)->lockForUpdate()->first();
        $this->assertNotNull($locked);
        $this->assertSame(1, (int) $locked->stock_quantity);

        // B's real checkout must block on A's variant lock (1205), not
        // oversell the last unit.
        $this->useConnection(self::CONN_B);
        $this->shortenLockWaitTimeout(self::CONN_B);
        $this->assertBlocksOnLock(
            fn () => app(CheckoutService::class)->confirm(
                Cart::query()->where('public_id', $cartB)->firstOrFail(),
                $fingerprintB,
                $payloadB['customer'],
                $payloadB['consent'],
                $payloadB['idempotency_key']
            ),
            'second concurrent checkout'
        );

        // A completes the real checkout inside its transaction and commits.
        $this->useConnection(self::CONN_A);
        $payloadA = $this->confirmPayload($cartA, $fingerprintA);
        $orderA = app(CheckoutService::class)->confirm(
            Cart::query()->where('public_id', $cartA)->firstOrFail(),
            $fingerprintA,
            $payloadA['customer'],
            $payloadA['consent'],
            $payloadA['idempotency_key']
        );
        DB::connection(self::CONN_A)->commit();

        // B retries after the commit (same idempotency key: the blocked
        // attempt rolled back, so this is not a replay): OUT_OF_STOCK 409.
        $this->useConnection(self::CONN_B);
        try {
            app(CheckoutService::class)->confirm(
                Cart::query()->where('public_id', $cartB)->firstOrFail(),
                $fingerprintB,
                $payloadB['customer'],
                $payloadB['consent'],
                $payloadB['idempotency_key']
            );
            $this->fail('checkout of the last unit after concurrent checkout committed must be refused');
        } catch (SaveraApiException $e) {
            $this->assertSame('OUT_OF_STOCK', $e->errorCode);
            $this->assertSame(409, $e->status);
            $this->assertSame(0, $e->details['available_quantity'] ?? null);
        }

        $this->useConnection(self::CONN_A);
        $this->assertSame(1, Order::query()->count(), 'exactly one order for the last unit');
        $this->assertSame($orderA->id, Order::query()->firstOrFail()->id);
        $this->assertSame(0, $variant->fresh()->stock_quantity, 'stock deducted once, never negative');
        $deductions = StockMovement::query()
            ->where('variant_id', $variant->id)->where('reason', 'order_confirmed')->get();
        $this->assertCount(1, $deductions, 'exactly one order_confirmed movement');
        $this->assertSame(-1, $deductions->first()->delta);
        $this->assertSame('active', Cart::query()
            ->where('public_id', $cartB)->firstOrFail()->status, 'losing cart not converted');
    }

    private function useConnection(string $name): void
    {
        config(['database.default' => $name]);
        DB::setDefaultConnection($name);
    }

    private function shortenLockWaitTimeout(string $connection): void
    {
        // Make lock blocking observable in ~2s instead of the InnoDB
        // default (~50s). Session-scoped to connection B only.
        DB::connection($connection)->statement('SET SESSION innodb_lock_wait_timeout = 2');
    }

    /**
     * The callable must block on connection A's held row lock and fail
     * with MySQL 1205 (lock wait timeout). Succeeding, or failing any
     * other way, means the lock did not protect the race.
     */
    private function assertBlocksOnLock(callable $attempt, string $label): void
    {
        $startedAt = microtime(true);
        try {
            $attempt();
        } catch (QueryException $e) {
            $elapsed = microtime(true) - $startedAt;
            $mysqlCode = (int) ($e->errorInfo[1] ?? 0);
            $this->assertTrue(
                $mysqlCode === 1205 || str_contains($e->getMessage(), 'Lock wait timeout'),
                "{$label} failed, but not by lock wait timeout (MySQL code {$mysqlCode}): {$e->getMessage()}"
            );
            $this->assertGreaterThanOrEqual(
                1.0,
                $elapsed,
                "{$label} must actually wait on the held lock, not fail instantly"
            );

            return;
        }

        $this->fail("{$label} proceeded while connection A held the row lock — lockForUpdate() did not block it");
    }
}
