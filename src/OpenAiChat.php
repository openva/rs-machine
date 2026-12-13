<?php

declare(strict_types=1);

namespace RsMachine;

use Closure;
use Log;

/**
 * Asks OpenAI's chat completions API, as days' briefs and posts do (see richmondsunlight.com's
 * DayBrief::draft(), which takes what completer() returns): a reasoning model, which takes no
 * temperature, and whose reasoning counts against the completion limit. It honors OpenAI's spend
 * limit, as every task that uses OpenAI must (see OpenAiQuota).
 */
final class OpenAiChat
{
    /**
     * A function that asks the model: given the messages, it returns what the model wrote, or null
     * (having logged why).
     *
     * @param string $key OPENAI_KEY
     * @param string $model
     * @param string $task Who's asking, for the log
     * @param bool $exhausted Set to true if OpenAI's spend limit is found to have been reached
     * @return Closure(array): ?string
     */
    public static function completer(
        string $key,
        string $model,
        string $task,
        Log $log,
        OpenAiQuota $quota,
        bool &$exhausted
    ): Closure {
        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
        ]);

        return function (array $messages) use ($ch, $model, $task, $log, $quota, &$exhausted): ?string {
            if ($exhausted) {
                return null;
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
                'model'                 => $model,
                'messages'              => $messages,
                'reasoning_effort'      => 'low',
                'max_completion_tokens' => 3000,
            ]));
            $response = curl_exec($ch);
            if ($response === false) {
                $log->put($task . ': The OpenAI request failed: ' . curl_error($ch), 5);
                return null;
            }
            $decoded = json_decode((string) $response, true);
            if (OpenAiQuota::isExhausted($decoded)) {
                $quota->recordExhausted($log, $task, $decoded);
                $exhausted = true;
                return null;
            }
            $content = $decoded['choices'][0]['message']['content'] ?? null;
            if (!is_string($content) || trim($content) === '') {
                $why = $decoded['error']['message'] ?? ($decoded['choices'][0]['finish_reason'] ?? 'no reason given');
                $log->put($task . ': OpenAI wrote nothing: ' . $why, 5);
                return null;
            }
            $quota->clear();

            return $content;
        };
    }
}
