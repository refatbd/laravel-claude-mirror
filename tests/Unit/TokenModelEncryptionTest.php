<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Illuminate\Support\Facades\DB;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorSetting;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class TokenModelEncryptionTest extends TestCase
{
    public function test_encrypts_credentials_at_rest_and_hides_secrets_from_serialization(): void
    {
        $token = ClaudeMirrorToken::create([
            'name' => 'Personal Pro',
            'email' => 'refat@example.com',
            'session_key' => 'sk-ant-sid01-secret-value-xyz',
            'cf_clearance' => 'cf-clearance-secret-999',
            'user_agent' => 'Mozilla/5.0 Test',
            'proxy_url' => 'http://user:pass@127.0.0.1:8888',
            'org_id' => 'org-1111-2222',
            'plan_type' => 'pro',
            'account_meta' => ['organizations' => [['uuid' => 'org-1111-2222', 'name' => 'Personal']]],
            'status' => 'active',
        ]);

        $raw = DB::table('claude_mirror_tokens')->where('id', $token->id)->first();
        $this->assertNotNull($raw);
        $this->assertNotSame('sk-ant-sid01-secret-value-xyz', $raw->session_key);
        $this->assertNotSame('cf-clearance-secret-999', $raw->cf_clearance);
        $this->assertNotSame('http://user:pass@127.0.0.1:8888', $raw->proxy_url);
        $this->assertSame(hash('sha256', 'sk-ant-sid01-secret-value-xyz'), $raw->token_hash);
        $this->assertIsString($raw->account_meta);
        $this->assertStringNotContainsString('org-1111-2222', $raw->account_meta);

        $fresh = ClaudeMirrorToken::findOrFail($token->id);
        $this->assertSame('sk-ant-sid01-secret-value-xyz', $fresh->session_key);
        $this->assertSame('cf-clearance-secret-999', $fresh->cf_clearance);
        $this->assertSame('http://user:pass@127.0.0.1:8888', $fresh->proxy_url);
        $this->assertSame('org-1111-2222', $fresh->account_meta['organizations'][0]['uuid']);

        $serialized = $fresh->toArray();
        $this->assertArrayNotHasKey('session_key', $serialized);
        $this->assertArrayNotHasKey('cf_clearance', $serialized);
        $this->assertArrayNotHasKey('proxy_url', $serialized);
        $this->assertArrayNotHasKey('account_meta', $serialized);
    }

    public function test_atomic_concurrency_slot_acquisition_and_release(): void
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-slot-test',
            'org_id' => 'org-slot',
            'status' => 'active',
        ]);

        $this->assertTrue($token->tryAcquireSlot(2));
        $this->assertTrue($token->tryAcquireSlot(2));
        $this->assertFalse($token->tryAcquireSlot(2));
        $this->assertSame(2, $token->fresh()->active_requests);

        $token->releaseSlot(true, null);
        $fresh = $token->fresh();
        $this->assertSame(1, $fresh->active_requests);
        $this->assertSame(1, $fresh->total_requests);
        $this->assertSame(0, $fresh->consecutive_errors);

        $token->releaseSlot(false, 60);
        $failed = $token->fresh();
        $this->assertSame(0, $failed->active_requests);
        $this->assertSame(1, $failed->consecutive_errors);
        $this->assertSame('cooldown', $failed->status);
        $this->assertNotNull($failed->cooldown_until);
    }

    public function test_settings_model_and_claude_mirror_hook_registry(): void
    {
        ClaudeMirrorSetting::setValue('transport.driver', 'sidecar');
        $this->assertSame('sidecar', ClaudeMirrorSetting::getValue('transport.driver'));

        ClaudeMirrorSetting::setJson('test.list', ['a' => 1]);
        $this->assertSame(['a' => 1], ClaudeMirrorSetting::getJson('test.list'));

        $guard = static fn (): bool => true;
        ClaudeMirror::shouldProxyRequestUsing($guard);
        $this->assertSame($guard, ClaudeMirror::resolveProxyRequestGuard());

        ClaudeMirror::shouldProxyRequestUsing(null);
        $this->assertNull(ClaudeMirror::resolveProxyRequestGuard());
    }
}
