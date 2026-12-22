<?php

namespace App\Services;

use App\Exceptions\OpenAiAuthenticationException;
use GuzzleHttp\Handler\StreamHandler;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** 現場3Dと今日の現場で使う Responses API。画像解析は別設定。 */
class OpenAiTextService
{
    /**
     * @param  list<array{role: string, content: string}>  $input
     * @return array{text: string, model: string, truncated: bool, usage: array}
     */
    public function generate(string $model, string $instructions, array $input, int $maxOutputTokens, bool $json = false): array
    {
        $key = trim((string) config('services.openai.api_key'));
        if ($key === '') {
            throw new OpenAiAuthenticationException('OpenAI API key not configured.');
        }

        $payload = [
            'model' => $model,
            'store' => false,
            'instructions' => $instructions,
            'input' => $input,
            'max_output_tokens' => $maxOutputTokens,
        ];
        if ($json) {
            $payload['text'] = ['format' => ['type' => 'json_object']];
        }

        // 本番の PHP cURL の代わりに、画像解析と同じ OpenSSL ストリームを使う。
        $response = Http::withToken($key)
            ->setHandler(new StreamHandler)
            ->withoutRedirecting()
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(max(20, (int) config('services.openai.timeout', 90)))
            ->post(rtrim((string) config('services.openai.base_url'), '/').'/responses', $payload);

        // 認証エラーの本文にはキーの一部が含まれるため、ログや画面に渡さない。
        $status = $response->status();
        if ($status === 401 || $status === 403) {
            throw new OpenAiAuthenticationException("OpenAI API HTTP {$status}");
        }
        if (! $response->successful()) {
            throw new RuntimeException("OpenAI API HTTP {$status}");
        }

        $truncated = $response->json('status') === 'incomplete'
            && $response->json('incomplete_details.reason') === 'max_output_tokens';
        if ($response->json('status') !== 'completed' && ! ($truncated && ! $json)) {
            throw new RuntimeException('OpenAI API の応答が完了しませんでした。');
        }

        $text = '';
        foreach ((array) $response->json('output', []) as $item) {
            if (($item['type'] ?? null) !== 'message' || ($item['role'] ?? null) !== 'assistant') {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (($part['type'] ?? null) === 'output_text') {
                    $text .= (string) ($part['text'] ?? '');
                }
            }
        }
        if (trim($text) === '') {
            throw new RuntimeException('OpenAI API の回答が空でした。');
        }

        return [
            'text' => trim($text),
            'model' => (string) ($response->json('model') ?: $model),
            'truncated' => $truncated,
            'usage' => (array) $response->json('usage', []),
        ];
    }
}
