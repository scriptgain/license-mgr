<?php

namespace Tests\Feature;

use App\Services\OnlineLicenseCheck;
use Illuminate\Support\Carbon;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Commit c0dc089 added the replay check to the phone-home path but never
 * committed the method it calls, so OnlineLicenseCheck::check() fataled with
 * "Call to undefined method ...::freshnessProblem()" on every run. That is the
 * self-update path, so license-demo silently stopped updating at 1.1.3.
 *
 * These pin the behaviour the commit message specified: refuse any answer that
 * does not echo the nonce or that was issued outside a 10 minute window, and
 * never turn either into a lock.
 */
class OnlineLicenseFreshnessTest extends TestCase
{
    private function freshness(array $response, string $nonce): ?string
    {
        $m = new ReflectionMethod(OnlineLicenseCheck::class, 'freshnessProblem');
        $m->setAccessible(true);

        return $m->invoke(new OnlineLicenseCheck, $response, $nonce);
    }

    public function test_the_method_the_phone_home_path_calls_exists(): void
    {
        // The regression itself: check() calls this, so its absence is a fatal.
        $this->assertTrue(
            method_exists(OnlineLicenseCheck::class, 'freshnessProblem'),
            'OnlineLicenseCheck::check() calls freshnessProblem(); without it every license check fatals'
        );
    }

    public function test_a_fresh_answer_that_echoes_the_nonce_passes(): void
    {
        $this->assertNull($this->freshness(
            ['nonce' => 'abc123', 'issued_at' => Carbon::now()->toIso8601String()],
            'abc123'
        ));
    }

    public function test_a_response_that_echoes_the_wrong_nonce_is_refused(): void
    {
        $why = $this->freshness(
            ['nonce' => 'not-the-one', 'issued_at' => Carbon::now()->toIso8601String()],
            'abc123'
        );

        $this->assertNotNull($why);
        $this->assertStringContainsString('nonce', $why);
    }

    public function test_an_older_vendor_that_omits_the_nonce_still_works(): void
    {
        // ScriptGain omits the field for clients that never sent one. Refusing
        // on absence would break against an older vendor deployment.
        $this->assertNull($this->freshness(
            ['issued_at' => Carbon::now()->toIso8601String()],
            'abc123'
        ));
    }

    public function test_a_response_with_no_issue_time_is_refused(): void
    {
        $this->assertNotNull($this->freshness(['nonce' => 'abc123'], 'abc123'));
    }

    public function test_a_recorded_response_ages_out(): void
    {
        $why = $this->freshness(
            ['nonce' => 'abc123', 'issued_at' => Carbon::now()->subMinutes(60)->toIso8601String()],
            'abc123'
        );

        $this->assertNotNull($why);
        $this->assertStringContainsString('issued more than', $why);
    }

    public function test_a_future_dated_response_is_refused_but_small_skew_is_allowed(): void
    {
        $this->assertNotNull($this->freshness(
            ['nonce' => 'abc123', 'issued_at' => Carbon::now()->addHours(2)->toIso8601String()],
            'abc123'
        ));

        // Within response_skew_minutes (5): the two clocks are independent.
        $this->assertNull($this->freshness(
            ['nonce' => 'abc123', 'issued_at' => Carbon::now()->addMinutes(2)->toIso8601String()],
            'abc123'
        ));
    }

    public function test_an_unreadable_issue_time_is_refused_rather_than_throwing(): void
    {
        $this->assertNotNull($this->freshness(
            ['nonce' => 'abc123', 'issued_at' => 'not-a-date-at-all'],
            'abc123'
        ));
    }
}
