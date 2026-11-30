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
