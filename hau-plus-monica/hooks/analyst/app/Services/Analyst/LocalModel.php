<?php

namespace App\Services\Analyst;

use Throwable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

/**
 * 집 서버의 Ollama에게 문장을 명령으로 바꿔 달라고 한다. 외부로 나가는 요청은 없다.
 */
class LocalModel
{
    public const ACTIONS = ['reminder', 'note', 'task', 'call', 'activity', 'tag', 'relate', 'find', 'no_contact', 'birthdays', 'upcoming', 'tasks', 'unknown'];

    public function enabled(): bool
    {
        return config('analyst.ollama_url') !== '';
    }

    /**
     * @return array|null 형식에 맞는 답, 연결이 안 되면 null
     */
    public function interpret(string $text, string $today, array $names): ?array
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'people' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 2],
                'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD 또는 빈 문자열'],
                'text' => ['type' => 'string'],
                'days' => ['type' => 'integer'],
            ],
            'required' => ['action', 'people', 'date', 'text', 'days'],
        ];

        $system = <<<TXT
너는 연락처 관리 프로그램의 명령 해석기다. 사용자의 한국어 문장을 JSON 하나로만 바꾼다. 오늘은 {$today}.
action 뜻: reminder=날짜에 알림, note=인물 메모, task=할 일, call=통화 기록, activity=함께 한 일 기록, tag=인물 태그, relate=두 인물을 관계로 연결, find=인물 정보 보기, no_contact=오래 연락 안 한 사람, birthdays=다가오는 생일, upcoming=다가오는 알림, tasks=할 일 목록, unknown=해당 없음.
people은 문장에 나온 사람 이름만 적는다. date는 필요할 때만 YYYY-MM-DD, 없으면 "". text는 저장할 내용만 짧게, 없으면 "". days는 no_contact에서 지난 날수, 아니면 0. 문장에 없는 내용은 지어내지 않는다. 확실하지 않으면 unknown.
TXT;
        if ($names) {
            $system .= "\n아는 사람: ".implode(', ', array_slice($names, 0, 80));
        }

        try {
            $response = Http::timeout(config('analyst.timeout'))->connectTimeout(4)
                ->post(config('analyst.ollama_url').'/api/chat', [
                    'model' => config('analyst.model'),
                    'stream' => false,
                    'think' => false,
                    'format' => $schema,
                    'options' => ['temperature' => 0],
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $text],
                    ],
                ]);
            if (! $response->successful()) {
                Log::warning('analyst: Ollama 응답 '.$response->status());

                return null;
            }
            $answer = json_decode((string) $response->json('message.content'), true);
        } catch (Throwable $e) {
            Log::warning('analyst: Ollama 연결 실패 '.get_class($e));

            return null;
        }

        if (! is_array($answer) || ! in_array($answer['action'] ?? null, self::ACTIONS, true)) {
            return ['action' => 'unknown', 'people' => [], 'date' => '', 'text' => '', 'days' => 0];
        }

        return [
            'action' => $answer['action'],
            'people' => array_slice(array_values(array_filter((array) ($answer['people'] ?? []), 'is_string')), 0, 2),
            'date' => is_string($answer['date'] ?? null) ? $answer['date'] : '',
            'text' => is_string($answer['text'] ?? null) ? trim($answer['text']) : '',
            'days' => max(0, min(3650, (int) ($answer['days'] ?? 0))),
        ];
    }
}
