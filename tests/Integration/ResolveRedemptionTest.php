<?php

namespace Tests\Integration;

use App\Actions\Rewards\RedeemReward;
use App\Actions\Rewards\ResolveRedemption;
use App\Models\LedgerEntry;
use App\Models\Redemption;
use App\Models\Reward;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\MySqlTestCase;

class ResolveRedemptionTest extends MySqlTestCase
{
    private User $admin;

    private Redemption $claim;

    private Wallet $wallet;

    private Reward $reward;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->wallet = Wallet::factory()->create(['balance' => 12]);
        $this->reward = Reward::factory()->create(['is_active' => true]);
        $this->claim = (new RedeemReward)->execute($this->wallet->user_id, $this->reward->id, (string) Str::uuid(), 10);
    }

    public function test_only_an_authenticated_admin_can_resolve(): void
    {
        $url = route('admin.resolve', $this->claim);
        $this->postJson($url, ['status' => 'delivered'])->assertUnauthorized();
        $this->actingAs($this->wallet->user)->postJson($url, ['status' => 'delivered'])->assertForbidden();
        $this->actingAs($this->admin)->postJson($url, ['status' => 'cancelled'])->assertJsonValidationErrors('reason');
        $this->postJson($url, ['status' => 'pending'])->assertJsonValidationErrors('status');
        $this->assertSame('pending', $this->claim->fresh()->status);
    }

    public function test_admin_sign_in_filters_and_sign_out(): void
    {
        // Chat polling must not consume the sign-in rate limit.
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/simulator', ['action' => 'state'])->assertOk();
        }
        $participant = User::factory()->create(['password' => 'test-only']);
        $this->post('/admin/login', ['email' => $participant->email, 'password' => 'test-only'])->assertSessionHasErrors();
        $this->assertGuest();
        $this->admin->update(['password' => 'admin-test-only']);
        $this->post('/admin/login', ['email' => $this->admin->email, 'password' => 'admin-test-only'])->assertRedirect('/admin');
        $this->get('/admin?search=%23'.$this->claim->id)->assertOk()->assertSee($this->claim->reward_title);
        $this->get('/admin?status=cancelled')->assertDontSee($this->claim->reward_title);
        $this->post('/admin/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_delivery_is_final_and_has_no_second_charge(): void
    {
        $url = route('admin.resolve', $this->claim);
        $this->actingAs($this->admin)->post($url, ['status' => 'delivered'])->assertSessionHas('success');
        $this->post($url, ['status' => 'delivered'])->assertSessionHas('success');
        $this->post($url, ['status' => 'cancelled', 'reason' => 'Late'])->assertSessionHasErrors('status');
        $this->assertSame('delivered', $this->claim->refresh()->status);
        $this->assertSame($this->admin->id, $this->claim->resolved_by);
        $this->assertNotNull($this->claim->resolved_at);
        $this->assertSame(2, $this->wallet->refresh()->balance);
        $this->assertSame(0, $this->reward->refresh()->stock);
        $this->assertDatabaseCount('ledger_entries', 1);
    }

    public function test_cancel_uses_original_price_once_and_preserves_the_first_resolution(): void
    {
        $this->reward->update(['price' => 100, 'is_active' => false]);
        $url = route('admin.resolve', $this->claim);
        $this->actingAs($this->admin)->post($url, ['status' => 'cancelled', 'reason' => 'Unavailable'])->assertSessionHas('success');
        $this->actingAs(User::factory()->create(['is_admin' => true]))->post($url, ['status' => 'cancelled', 'reason' => 'Retry'])->assertSessionHas('success');
        $this->post($url, ['status' => 'delivered'])->assertSessionHasErrors('status');
        $this->assertSame('cancelled', $this->claim->refresh()->status);
        $this->assertSame('Unavailable', $this->claim->cancellation_reason);
        $this->assertSame($this->admin->id, $this->claim->resolved_by);
        $this->assertSame(12, $this->wallet->refresh()->balance);
        $this->assertSame(1, $this->reward->refresh()->stock);
        $this->assertSame([-10, 10], $this->claim->ledgerEntries()->orderBy('id')->pluck('amount')->all());
        $this->get('/admin?status=cancelled')->assertSee('Unavailable');
    }

    public function test_invalid_debit_cannot_fund_a_refund(): void
    {
        LedgerEntry::sole()->update(['amount' => -1]);
        $this->actingAs($this->admin)->post(route('admin.resolve', $this->claim), ['status' => 'cancelled', 'reason' => 'Error'])->assertSessionHasErrors();
        $this->assertSame('pending', $this->claim->fresh()->status);
        $this->assertSame(2, $this->wallet->fresh()->balance);
        $this->assertDatabaseCount('ledger_entries', 1);
    }

    public function test_failed_final_update_rolls_back_the_entire_refund(): void
    {
        Redemption::updating(fn () => false);
        try {
            (new ResolveRedemption)->execute($this->admin, $this->claim->id, 'cancelled', 'Unavailable');
            $this->fail('Expected the status update to fail.');
        } catch (RuntimeException $error) {
            $this->assertSame('Could not save the resolution.', $error->getMessage());
            $this->assertSame('pending', $this->claim->fresh()->status);
            $this->assertSame(2, $this->wallet->fresh()->balance);
            $this->assertSame(0, $this->reward->fresh()->stock);
            $this->assertDatabaseCount('ledger_entries', 1);
        }
    }
}
