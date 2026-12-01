<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Sends WhatsApp messages through Green-API (green-api.com), which links to a WhatsApp account
 * like WhatsApp Web does. Used to post PNR alerts into the team's WhatsApp group.
 */
class GreenApiService
{
    /** @var string */
    private $apiUrl;
    /** @var string */
    private $instanceId;
    /** @var string */
    private $token;

    public function __construct(?string $apiUrl, ?string $instanceId, ?string $token)
    {
        $this->instanceId = preg_replace('/\D/', '', (string) $instanceId);
        $this->token = trim((string) $token);
        $this->apiUrl = rtrim(trim((string) $apiUrl), '/') ?: self::defaultApiUrl($this->instanceId);
    }

    public static function fromSettings(): self
    {
        return new self(
            AppSetting::get('pnr.whatsapp_api_url'),
            AppSetting::get('pnr.whatsapp_instance'),
            AppSetting::getSecret('pnr.whatsapp_token')
        );
    }

    /** Green-API hosts each instance on https://{first 4 digits}.api.greenapi.com */
    public static function defaultApiUrl(?string $instanceId): string
    {
        $digits = preg_replace('/\D/', '', (string) $instanceId);

        return strlen($digits) >= 4 ? 'https://' . substr($digits, 0, 4) . '.api.greenapi.com' : '';
    }

    public function isConfigured(): bool
    {
        return $this->instanceId !== '' && $this->token !== '' && $this->apiUrl !== '';
    }

    /** "authorized" when the WhatsApp account is linked and ready. */
    public function state(): string
    {
        return (string) ($this->call('GET', 'getStateInstance')['stateInstance'] ?? 'unknown');
    }

    /** WhatsApp groups of the linked account: [['id' => '…@g.us', 'name' => '…'], …] */
    public function groups(): array
    {
        $groups = [];
        foreach (['getContacts', 'getChats'] as $method) {
            foreach ($this->call('GET', $method) as $item) {
                $id = (string) ($item['id'] ?? '');
                if (substr($id, -5) === '@g.us') {
                    $groups[$id] = ['id' => $id, 'name' => trim((string) ($item['name'] ?? $item['contactName'] ?? '')) ?: $id];
                }
            }
            if ($groups) {
                break;
            }
        }

        uasort($groups, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });

        return array_values($groups);
    }

    /** Returns the WhatsApp message id. */
    public function sendMessage(string $chatId, string $message): string
    {
        $response = $this->call('POST', 'sendMessage', ['chatId' => $chatId, 'message' => $message]);
        if (empty($response['idMessage'])) {
            throw new RuntimeException('Green-API did not confirm the message.');
        }

        return (string) $response['idMessage'];
    }

    private function call(string $httpMethod, string $method, array $body = []): array
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('WhatsApp is not connected: enter the Green-API Instance ID and API token in PNR alert settings.');
        }

        $url = $this->apiUrl . '/waInstance' . $this->instanceId . '/' . $method . '/' . $this->token;

        try {
            $request = Http::timeout(20)->acceptJson();
            $response = $httpMethod === 'POST' ? $request->post($url, $body) : $request->get($url);
        } catch (Throwable $e) {
            throw new RuntimeException('Could not reach Green-API: ' . $this->hideToken($e->getMessage()));
        }

        if ($response->status() === 401 || $response->status() === 403) {
            throw new RuntimeException('Green-API refused the Instance ID / API token (HTTP ' . $response->status() . ').');
        }
        if (!$response->successful()) {
            throw new RuntimeException('Green-API error HTTP ' . $response->status() . ': ' . $this->hideToken(mb_substr($response->body(), 0, 200)));
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /** Never let the API token end up in logs or on screen. */
    private function hideToken(string $text): string
    {
        return $this->token === '' ? $text : str_replace($this->token, '***', $text);
    }
}
