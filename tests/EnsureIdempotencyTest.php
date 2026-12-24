<?php

declare(strict_types=1);

namespace AliMirzaei\Idempotency\Tests;

use AliMirzaei\Idempotency\ClaimResult;
use AliMirzaei\Idempotency\KeyStore;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;

class EnsureIdempotencyTest extends TestCase
{
    private int $charges = 0;

    private bool $gatewayDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        Route::post('/payments', function (Request $request) {
            if ($this->gatewayDown) {
                throw new RuntimeException('Gateway down');
            }

            $request->validate(['amount' => 'required|integer']);

            return response()->json(['id' => ++$this->charges], 201, ['Location' => '/payments/'.$this->charges]);
        })->middleware('idempotent');

        Route::post('/notes', fn () => ['ok' => true])->middleware('idempotent:optional');
    }

    public function test_a_retry_gets_the_first_response_and_does_not_charge_again(): void
    {
        $first = $this->pay('key-1')->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
        $second = $this->pay('key-1')->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($first->getContent(), $second->getContent());
        $second->assertHeader('Location', '/payments/1');
        $this->assertSame(1, $this->charges);
    }

    public function test_the_same_key_with_another_body_is_refused(): void
    {
        $this->pay('key-1', 100);
        $this->pay('key-1', 999)->assertUnprocessable();

        $this->assertSame(1, $this->charges);
    }

    public function test_the_header_is_required_unless_the_route_says_optional(): void
    {
        $this->postJson('/payments', ['amount' => 100])->assertBadRequest();
        $this->postJson('/notes')->assertOk();
        $this->pay(str_repeat('x', 256))->assertBadRequest();
    }

    public function test_a_server_error_can_be_retried_with_the_same_key(): void
    {
        $this->gatewayDown = true;
        $this->pay('key-1')->assertServerError();

        $this->gatewayDown = false;
        $this->pay('key-1')->assertCreated();
    }

    public function test_users_do_not_share_keys(): void
    {
        $this->actingAs((new User)->forceFill(['id' => 1]));
        $this->pay('key-1')->assertJson(['id' => 1]);

        $this->actingAs((new User)->forceFill(['id' => 2]));
        $this->pay('key-1')->assertJson(['id' => 2])->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_a_running_request_blocks_its_retry(): void
    {
        $this->pay('key-1');
        DB::table('idempotency_keys')->update(['response_status' => null]);

        $this->pay('key-1')->assertConflict()->assertHeader('Retry-After', '1');
    }

    public function test_a_replaced_request_cannot_overwrite_the_new_result(): void
    {
        $store = $this->app->make(KeyStore::class);
        $slow = $store->claim('id', 'same', 60);

        $this->travel(61)->seconds();
        $new = $store->claim('id', 'same', 60);
        $this->assertSame(ClaimResult::Acquired, $new->result);

        $store->complete('id', $new->owner, 201, [], 'new', 60);
        $store->complete('id', $slow->owner, 201, [], 'slow', 60);
        $store->release('id', $slow->owner);

        $this->assertSame('new', $store->claim('id', 'same', 60)->body);
    }

    public function test_keys_expire_and_are_pruned(): void
    {
        $this->pay('key-1');
        $this->travel(25)->hours();

        $this->artisan('idempotency:prune')->expectsOutput('Deleted 1 key(s).')->assertSuccessful();
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_only_one_of_twenty_simultaneous_requests_wins(): void
    {
        DB::disconnect();
        $startAt = microtime(true) + 0.3;
        $pids = [];

        for ($i = 0; $i < 20; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $store = $this->app->make(KeyStore::class);
                DB::connection()->getPdo();
                time_sleep_until($startAt);
                $code = $store->claim('id', 'same', 60)->result === ClaimResult::Acquired ? 0 : 1;
                pcntl_exec('/bin/sh', ['-c', "exit {$code}"]);
            }
            $pids[] = $pid;
        }

        $winners = 0;
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $winners += pcntl_wexitstatus($status) === 0 ? 1 : 0;
        }

        $this->assertSame(1, $winners);
    }

    private function pay(string $key, int $amount = 100): TestResponse
    {
        return $this->postJson('/payments', ['amount' => $amount], ['Idempotency-Key' => $key]);
    }
}
