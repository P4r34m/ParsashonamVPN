<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\Security\RequestSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    private const RELAY = 'https://localhost/api/admin/v1/support';

    public function test_two_devices_have_private_histories_and_bot_replies_survive_delivery_retries(): void
    {
        [$alice, $key] = $this->device();
        [$bob, $other] = $this->device();
        $draft = ['text' => 'اتصال قطع می‌شود', 'client_id' => (string) Str::uuid()];
        $sent = $this->signed('send', $alice, $key, $draft)->assertOk()->json();
        $alias = $sent['alias'];
        $id = $sent['message']['id'];
        $this->signed('send', $alice, $key, $draft)->assertOk()->assertJsonPath('message.id', $id);
        $this->signed('send', $alice, $key, ['text' => 'different'] + $draft)->assertConflict();
        $this->assertNotSame($draft['text'], DB::table('support_messages')->value('text'));
        $this->getJson(self::RELAY.'/pending')->assertUnauthorized();
        $this->postJson(self::RELAY.'/ack', ['ids' => [$id]])->assertUnauthorized();
        $this->admin();
        $packet = $this->getJson(self::RELAY.'/pending')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.device_id')->assertJsonPath('data.0.alias', $alias)
            ->assertJsonPath('data.0.text', $draft['text'])->json('data.0');
        $url = self::RELAY.'/conversations/'.$packet['conversation_id'];
        $this->postJson(self::RELAY.'/ack', ['ids' => [$id]])->assertOk();
        $this->postJson(self::RELAY.'/ack', ['ids' => [$id]])->assertOk();
        $this->getJson(self::RELAY.'/pending')->assertJsonCount(0, 'data');
        $response = ['client_id' => (string) Str::uuid(), 'text' => 'بررسی شد'];
        $this->postJson($url.'/reply', $response)->assertOk()->assertJsonPath('message.role', 'support');
        $this->postJson($url.'/reply', $response)->assertOk();
        $this->getJson($url.'/history')->assertJsonCount(2, 'messages');
        $this->signed('history', $alice, $key, ['after_id' => $id])->assertOk()->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.text', $response['text'])->assertHeader('Cache-Control', 'no-store, private');

        $bobHistory = $this->signed('history', $bob, $other, ['conversation_id' => $packet['conversation_id']])->assertOk();
        $bobHistory->assertJsonCount(0, 'messages');
        $this->assertNotSame($alias, $bobHistory->json('alias'));
        $this->getJson(self::RELAY.'/conversations')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.conversation_id', $packet['conversation_id']);
    }

    public function test_chat_always_requires_a_matching_active_device_key(): void
    {
        config(['vpn.request.require_signature' => false]);
        [$id, $key] = $this->device();
        [, $otherKey] = $this->device();
        $this->signed('history', $id, $otherKey)->assertForbidden();
        $this->signed('send', (string) Str::uuid(), $key)->assertUnauthorized();
        Device::findOrFail($id)->update(['status' => 'superseded']);
        $this->signed('history', $id, $key)->assertUnauthorized();
        $this->assertDatabaseCount('support_conversations', 0);
    }

    public function test_history_pages_are_ordered_complete_and_only_valid_text_is_accepted(): void
    {
        [$id, $key] = $this->device();
        foreach (['', "a\0b", str_repeat('x', 3001)] as $text) {
            $this->signed('send', $id, $key, ['text' => $text, 'client_id' => (string) Str::uuid()])->assertUnprocessable();
        }
        $this->assertDatabaseCount('support_messages', 0);
        $chat = SupportConversation::forDevice(Device::findOrFail($id));
        for ($i = 1; $i <= 51; $i++) {
            $chat->addMessage('user', ['client_id' => (string) Str::uuid(), 'text' => "message $i"]);
        }
        $page = $this->signed('history', $id, $key)->assertJsonCount(50, 'messages')->assertJsonPath('has_more', true)
            ->assertJsonPath('messages.0.text', 'message 2')->assertJsonPath('messages.49.text', 'message 51')->json();
        $this->signed('history', $id, $key, ['before_id' => $page['messages'][0]['id']])
            ->assertJsonCount(1, 'messages')->assertJsonPath('has_more', false)->assertJsonPath('messages.0.text', 'message 1');
        $this->signed('history', $id, $key, ['after_id' => 0])->assertJsonCount(50, 'messages')
            ->assertJsonPath('messages.49.text', 'message 50')->assertJsonPath('has_more', true);
        $this->signed('history', $id, $key, ['after_id' => 1, 'before_id' => 5])->assertUnprocessable();
        $this->admin();
        $this->getJson(self::RELAY.'/conversations/'.$chat->public_id.'/history?limit=1')->assertOk()
            ->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.text', 'message 51')->assertJsonPath('has_more', true);
    }

    public function test_diagnostic_requests_require_admin_access_and_only_the_signed_owner_can_share_a_report(): void
    {
        [$alice, $key] = $this->device();
        [$bob, $other] = $this->device();
        $chat = SupportConversation::forDevice(Device::findOrFail($alice));
        $thread = self::RELAY.'/conversations/'.$chat->public_id;
        $url = $thread.'/diagnostics';
        $request = ['client_id' => (string) Str::uuid(), 'levels' => ['error', 'info']];
        $this->postJson($url, $request)->assertUnauthorized();
        $this->admin();
        foreach ([[], ['debug'], ['info', 'info']] as $invalid) {
            $this->postJson($url, ['levels' => $invalid] + $request)->assertUnprocessable();
        }
        $prompt = $this->postJson($url, $request)->assertOk()->assertJsonPath('message.kind', 'diagnostic_request')
            ->assertJsonPath('message.levels', ['info', 'error'])->assertJsonPath('message.status', 'pending')
            ->assertJsonPath('message.request_id', $request['client_id'])->json('message');
        $this->postJson($url, ['levels' => ['info', 'error']] + $request)->assertOk()->assertJsonPath('message.id', $prompt['id']);
        $this->postJson($url, ['levels' => ['warning']] + $request)->assertConflict();
        $this->postJson($thread.'/reply', ['client_id' => $request['client_id'], 'text' => $prompt['text']])->assertConflict();
        $this->signed('history', $alice, $key)->assertOk()->assertJsonPath('messages.0.kind', 'diagnostic_request');
        $this->signed('history', $bob, $other)->assertOk()->assertJsonCount(0, 'messages');
        $this->getJson(self::RELAY.'/pending')->assertJsonCount(0, 'data');
        $report = "Parsashonam VPN 1.0.17\n".now('Asia/Tehran')->format('Y-m-d H:i:s \U\T\CP')
            .'  [ERROR] /api/v1/settings route=mobile http=503 API-DOWN-503 ref=ad52e7804256';
        $body = ['request_id' => $request['client_id'], 'approved' => true, 'report' => $report];
        $this->signed('diagnostics/respond', $alice, $other, $body)->assertForbidden();
        $this->signed('diagnostics/respond', $bob, $other, $body)->assertNotFound();
        $this->signed('send', $alice, $key, ['kind' => 'diagnostic_report', 'client_id' => (string) Str::uuid(), 'text' => $report])->assertUnprocessable();

        $reply = $this->signed('diagnostics/respond', $alice, $key, $body)->assertOk()
            ->assertJsonPath('message.status', 'approved')->assertJsonPath('message.kind', 'diagnostic_report')
            ->assertJsonPath('message.request_id', $request['client_id'])->json('message');
        $this->assertStringEndsWith("\n".$report, $reply['text']);
        $this->assertStringNotContainsString($report, DB::table('support_messages')->where('id', $reply['id'])->value('text'));
        $this->signed('diagnostics/respond', $alice, $key, $body)->assertOk()->assertJsonPath('message.id', $reply['id']);
        $this->signed('diagnostics/respond', $alice, $key, ['request_id' => $request['client_id'], 'approved' => false])->assertConflict();
        $this->signed('history', $alice, $key, ['after_id' => $prompt['id']])->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $reply['id']);
        $this->getJson($thread.'/history')->assertJsonCount(2, 'messages')->assertJsonPath('messages.0.status', 'approved');
        $this->getJson(self::RELAY.'/pending')->assertJsonCount(1, 'data')->assertJsonPath('data.0.text', $reply['text'])
            ->assertJsonPath('data.0.request_id', $request['client_id'])->assertJsonPath('data.0.conversation_id', $chat->public_id);
        $this->postJson(self::RELAY.'/ack', ['ids' => [$reply['id']]])->assertOk();
        $this->getJson(self::RELAY.'/pending')->assertJsonCount(0, 'data');
    }

    public function test_declining_is_idempotent_and_never_accepts_attached_logs(): void
    {
        [$id, $key] = $this->device();
        $chat = SupportConversation::forDevice(Device::findOrFail($id));
        $requestId = (string) Str::uuid();
        $chat->requestDiagnostics(['client_id' => $requestId, 'levels' => ['warning']]);
        $body = ['request_id' => $requestId, 'approved' => false];
        $this->signed('diagnostics/respond', $id, $key, $body + ['report' => 'secret'])->assertUnprocessable();
        $this->signed('diagnostics/respond', $id, $key, ['approved' => 0] + $body)->assertUnprocessable();
        $this->signed('diagnostics/respond', $id, $key, ['request_id' => $requestId])->assertUnprocessable();
        $this->assertDatabaseCount('support_messages', 1);
        $decision = $this->signed('diagnostics/respond', $id, $key, $body)->assertOk()->assertJsonPath('message.kind', 'diagnostic_declined')
            ->assertJsonPath('message.status', 'declined')->json('message.id');
        $this->signed('diagnostics/respond', $id, $key, $body)->assertOk()->assertJsonPath('message.id', $decision);
        $this->signed('diagnostics/respond', $id, $key, ['approved' => true, 'report' => "Parsashonam VPN 1.0.17\nNo matching events."] + $body)->assertConflict();
        $this->assertDatabaseCount('support_messages', 2);
    }

    public function test_only_sanitized_recent_preview_lines_at_the_selected_levels_are_accepted(): void
    {
        [$id, $key] = $this->device();
        $chat = SupportConversation::forDevice(Device::findOrFail($id));
        $requestId = (string) Str::uuid();
        $chat->requestDiagnostics(['client_id' => $requestId, 'levels' => ['warning']]);
        $stamp = now('UTC')->format('Y-m-d H:i:s').' UTCZ';
        $yesterday = now('UTC')->subHours(25)->format('Y-m-d H:i:s').' UTCZ';
        $header = "Parsashonam VPN 1.0.17\n";
        $body = ['request_id' => $requestId, 'approved' => true];
        foreach ([
            $stamp.'  [WARNING] https://private.test/?token=secret',
            $stamp.'  [WARNING] /api/v1/quota?token=secret route=wifi http=400',
            $stamp.'  [WARNING] tunnel disconnected 192.0.2.1',
            $stamp.'  [INFO] tunnel connected', $yesterday.'  [WARNING] tunnel disconnected',
            str_repeat('x', 2801), '',
        ] as $invalid) {
            $this->signed('diagnostics/respond', $id, $key, $body + ['report' => $header.$invalid])->assertUnprocessable();
        }
        $this->assertDatabaseCount('support_messages', 1);
        $this->signed('diagnostics/respond', $id, $key, $body + ['report' => $header.'رویدادی برای نمایش نیست.'])->assertOk();
        $this->assertDatabaseCount('support_messages', 2);
    }

    private function admin(): void
    {
        User::factory()->create(['email' => 'support@example.com', 'password' => 'support-password']);
        $this->withBasicAuth('support@example.com', 'support-password');
    }

    private function device(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $public = preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
        $device = Device::create(['sign_public' => $public, 'status' => 'active', 'verified_until' => now()->addDay()]);

        return [$device->id, $key];
    }

    private function signed(string $action, string $id, OpenSSLAsymmetricKey $key, array $fields = []): TestResponse
    {
        $path = '/api/v1/support/'.$action;
        $ts = (int) round(microtime(true) * 1000);
        $nonce = bin2hex(random_bytes(16));
        $raw = json_encode(['device_id' => $id, 'ts' => $ts, 'nonce' => $nonce] + $fields, JSON_THROW_ON_ERROR);
        openssl_sign(RequestSecurity::stringToSign('POST', $path, $ts, $nonce, $raw), $sig, $key, OPENSSL_ALGO_SHA256);

        return $this->call('POST', $path, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIG' => base64_encode($sig),
        ], $raw);
    }
}
