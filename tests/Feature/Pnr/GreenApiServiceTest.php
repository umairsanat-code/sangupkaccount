<?php

namespace Tests\Feature\Pnr;

use App\Services\GreenApiService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class GreenApiServiceTest extends TestCase
{
    private const URL = 'https://7107.api.greenapi.com/waInstance710700000000';

    public function test_api_url_comes_from_the_instance_id(): void
    {
        $this->assertSame('https://7107.api.greenapi.com', GreenApiService::defaultApiUrl('710700000000'));
        $this->assertFalse((new GreenApiService(null, '710700000000', ''))->isConfigured());
        $this->assertTrue((new GreenApiService(null, '710700000000', 'secret-token'))->isConfigured());
    }

    public function test_sends_a_message_to_the_group(): void
    {
        Http::fake([self::URL . '/sendMessage/secret-token' => Http::response(['idMessage' => 'ABC123'])]);

        $id = (new GreenApiService(null, '710700000000', 'secret-token'))->sendMessage('120363000000000000@g.us', 'Hello');

        $this->assertSame('ABC123', $id);
        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && $request['chatId'] === '120363000000000000@g.us'
                && $request['message'] === 'Hello';
        });
    }

    public function test_lists_only_groups(): void
    {
        Http::fake([self::URL . '/getContacts/secret-token' => Http::response([
            ['id' => '34600000000@c.us', 'name' => 'Ali', 'type' => 'user'],
            ['id' => '120363000000000001@g.us', 'name' => 'Sangu Group 26', 'type' => 'group'],
        ])]);

        $groups = (new GreenApiService(null, '710700000000', 'secret-token'))->groups();

        $this->assertSame([['id' => '120363000000000001@g.us', 'name' => 'Sangu Group 26']], $groups);
    }

    public function test_errors_never_show_the_token(): void
    {
        Http::fake([self::URL . '/sendMessage/secret-token' => Http::response('bad token secret-token', 500)]);

        try {
            (new GreenApiService(null, '710700000000', 'secret-token'))->sendMessage('x@g.us', 'Hi');
            $this->fail('An exception was expected');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('secret-token', $e->getMessage());
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }
}
