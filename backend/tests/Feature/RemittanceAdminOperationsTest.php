<?php

namespace Tests\Feature;

use App\Model\System\User;
use App\Permission\PlatformRoles;
use App\Repository\Remittance\YabandRemitMemberRepository;
use App\Service\Remittance\Yaband\Contract\YabandRemitSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RemittanceAdminOperationsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/admin/remittance';

    public function test_member_details_whitelist_kyc_status_and_mask_payout_drafts(): void
    {
        $member = User::factory()->create();
        $staff = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'support']);
        $members = app(YabandRemitMemberRepository::class);
        $members->saveState($members->getOrCreate($member->id), 'member-uid', [
            'kyc_status_code' => '5004', 'idv_status_code' => '2006', 'profile_status_code' => '3002',
            'remit_status_code' => '4001', 'remittance_enabled' => true, 'internal_report' => 'private-report',
        ]);
        $this->signIn($member);
        $this->putJson('/api/app/remittance/payout-account-drafts/'.Str::uuid(), [
            'payout_method' => 'bank', 'first_name' => 'First', 'last_name' => 'Last', 'account' => '0000000000001234',
        ])->assertOk();
        $path = self::ADMIN.'/members/'.$member->id;
        $this->getJson($path)->assertForbidden();
        $this->getJson($path.'/payout-account-drafts')->assertForbidden();

        $this->signIn($staff);
        $this->getJson($path)->assertOk()->assertJsonPath('data.kyc_code', '5004')
            ->assertJsonPath('data.kyc_details.idv_code', '2006')->assertJsonPath('data.kyc_details.profile_code', '3002')
            ->assertJsonPath('data.kyc_details.remittance_enabled', true)->assertDontSee('private-report');
        $this->getJson($path.'/payout-account-drafts')->assertOk()
            ->assertJsonPath('data.list.0.masked_account', '****1234')
            ->assertJsonPath('data.list.0.status', 'pending_verification')->assertDontSee('0000000000001234')
            ->assertJsonMissingPath('data.list.0.revision')->assertJsonMissingPath('data.list.0.first_name');
        $this->getJson(self::ADMIN.'/members/'.$staff->id)->assertNotFound();
    }

    public function test_notes_are_internal_deduplicated_and_audited_without_exposing_text_to_audit(): void
    {
        $member = User::factory()->create();
        $staff = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'support']);
        $readOnly = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'read_only']);
        $reference = $this->order($member);
        $path = self::ADMIN.'/orders/'.$reference;
        $data = ['request_id' => (string) Str::uuid(), 'note' => '内部付款核对记录'];
        $this->signIn($readOnly);
        $this->getJson($path.'/notes')->assertForbidden();
        $this->postJson($path.'/notes', $data)->assertForbidden();
        $this->signIn($staff);
        $id = $this->postJson($path.'/notes', $data)->assertOk()->json('data.id');
        $this->postJson($path.'/notes', $data)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson($path.'/notes', [...$data, 'note' => '改写旧备注'])->assertConflict();
        $this->getJson($path.'/notes')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.operator_name', $staff->name)->assertJsonPath('data.list.0.note', $data['note']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.timeline', [])->assertDontSee($data['note']);
        $this->signIn($member);
        $this->getJson('/api/app/remittance/orders/'.$reference)->assertOk()
            ->assertJsonMissingPath('data.timeline')->assertDontSee($data['note']);
        config(['remit.platform_admin_emails' => [$staff->email]]);
        $this->signIn($staff);
        $this->getJson(self::ADMIN.'/audit?action=order_note_added')->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.list.0.reference_id', $id)->assertDontSee($data['note']);
    }

    public function test_timeline_only_adds_each_verified_state_change_and_rejects_mismatched_orders(): void
    {
        config([
            'broadcasting.default' => 'log', 'remit.channel' => 'yaband',
            'yaband_remit.base_url' => 'https://timeline.example.test',
            'yaband_remit.mid' => 'timeline-mid', 'yaband_remit.password' => 'fixture',
        ]);
        $this->app->instance(YabandRemitSigner::class, new class implements YabandRemitSigner
        {
            public function sign(string $path, array $payload): string
            {
                return 'fixture-signature';
            }
        });
        $member = User::factory()->create();
        $reference = $this->order($member);
        $staff = User::factory()->create(['is_platform_staff' => true, 'platform_role' => 'operations']);
        $state = ['order_id' => 'unmatched', 'trade_id' => 'trade-'.$reference, 'income_status_code' => '00',
            'outgoing_status_code' => '05', 'refund_status_code' => '00', 'mid' => 'timeline-mid'];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$state) {
            $data = str_ends_with($request->url(), '/api/auth/login') ? [
                'token' => 'fixture-token', 'token_type' => 'Bearer', 'expires_at' => now()->addHour()->timestamp, 'expires_in' => 3600,
            ] : ['transaction_info' => $state];

            return Http::response(['status' => true, 'code' => 200, 'data' => $data]);
        });
        $this->signIn($staff);
        $path = self::ADMIN.'/orders/'.$reference;
        $this->postJson($path.'/refresh')->assertStatus(502);
        $this->getJson($path)->assertOk()->assertJsonPath('data.timeline', []);
        $state['order_id'] = $reference;
        $this->postJson($path.'/refresh')->assertOk();
        $this->postJson($path.'/refresh')->assertOk();
        $state['refund_status_code'] = '04';
        $this->postJson($path.'/refresh')->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(3, 'data.timeline')
            ->assertJsonPath('data.timeline.0.kind', 'payment')->assertJsonPath('data.timeline.0.state_code', '00')
            ->assertJsonPath('data.timeline.1.kind', 'payout')->assertJsonPath('data.timeline.1.state_code', '05')
            ->assertJsonPath('data.timeline.2.kind', 'refund')->assertJsonPath('data.timeline.2.state_code', '04');
    }

    private function order(User $member): string
    {
        $reference = (string) Str::uuid();
        DB::table('remittance_orders')->insert([
            'reference' => $reference, 'provider_trade_id' => 'trade-'.$reference, 'member_id' => $member->id,
            'white_label' => false, 'principal_minor' => 10000, 'income_code' => '02', 'outgoing_code' => '01',
            'refund_code' => '00', 'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10),
        ]);

        return $reference;
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken($user->is_platform_staff ? 'platform' : 'member', PlatformRoles::abilities($user))->plainTextToken);
    }
}
