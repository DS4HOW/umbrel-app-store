<?php

namespace App\Services\Analyst;

use Carbon\CarbonImmutable;

/**
 * 자주 쓰는 한국어 명령을 AI 없이 바로 알아듣는다.
 * 못 알아들으면 null을 돌려주고, 그때만 로컬 AI에게 묻는다.
 */
class CommandParser
{
    private const NUMBERS = ['한' => 1, '두' => 2, '세' => 3, '네' => 4, '다섯' => 5, '여섯' => 6, '일곱' => 7, '여덟' => 8, '아홉' => 9, '열' => 10];
    private const WEEKDAYS = ['월' => 1, '화' => 2, '수' => 3, '목' => 4, '금' => 5, '토' => 6, '일' => 7];
    private const NUM = '(\d+|한|두|세|네|다섯|여섯|일곱|여덟|아홉|열)';

    public const RELATIONS = [
        '절친' => 'bestfriend', '친구' => 'friend', '형제' => 'sibling', '자매' => 'sibling', '남매' => 'sibling',
        '사촌' => 'cousin', '동료' => 'colleague', '연인' => 'partner', '부부' => 'spouse',
    ];

    /**
     * @param  array<int, string[]>  $people  인물 id => 부를 수 있는 이름들
     */
    public function parse(string $text, CarbonImmutable $today, array $people): ?array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        [$found, $rest] = $this->findPeople($text, $people);
        $person = $found[0] ?? null;
        $base = ['people' => $found];

        if (preg_match('/^(도움말|도움|명령어|help|\?)/ui', $text)) {
            return ['action' => 'help'] + $base;
        }

        // 지우거나 고치는 일은 AI로 하지 않는다. 메모 내용에 든 말과 헷갈리지 않게 문장 끝만 본다.
        if (preg_match('/(삭제|지워|없애|제거)\s*(해)?\s*(줘|줄래|버려)?[.!?]*$/u', $text)) {
            return ['action' => 'refuse'] + $base;
        }

        if (! $person && preg_match('/(연락|통화|만나|만난|소식)\S*\s*(안|못|없|끊)|뜸(한|했)/u', $text)) {
            return ['action' => 'no_contact', 'days' => $this->duration($text) ?? 30] + $base;
        }

        if ((count($found) >= 2 && preg_match('/(관계|사이)/u', $rest)) || ($person && preg_match('/연결/u', $rest))) {
            $relation = 'friend';
            foreach (self::RELATIONS as $word => $type) {
                if (mb_strpos($rest, $word) !== false) {
                    $relation = $type;
                    break;
                }
            }

            return ['action' => 'relate', 'text' => $relation] + $base;
        }

        if ($person && preg_match('/사진/u', $rest)) {
            return ['action' => 'photo'] + $base;
        }

        if ($person && preg_match('/태그/u', $rest)) {
            $tag = trim(preg_replace('/태그(를|에|로)?|추가|달아|붙여|넣어|해\s*줘|줘|[:"\']/u', ' ', $rest));
            $tag = trim(preg_replace('/\s+/u', ' ', $tag));

            return ['action' => 'tag', 'text' => preg_replace('/(이라고|라고)$/u', '', $tag)] + $base;
        }

        if ($person && preg_match('/메모/u', $rest) && ! preg_match('/메모\S*\s*(보여|뭐|있|찾)/u', $rest)) {
            return ['action' => 'note', 'text' => $this->noteText($rest)] + $base;
        }

        $wantsList = preg_match('/(목록|보여|뭐|있어|있나|있니|다가오는|알려\s*줘$)/u', $text);

        if (preg_match('/할\s*일/u', $text)) {
            if (preg_match('/할\s*일\S*\s*(추가|등록|넣어|적어)|(추가|등록|넣어|적어)/u', $text)) {
                $task = preg_replace('/할\s*일(에|로|을)?|추가|등록|넣어|적어|해\s*줘|줘|[:]/u', ' ', $text);

                return ['action' => 'task', 'text' => $this->squash($task)] + $base;
            }

            return ['action' => 'tasks'] + $base;
        }

        [$date, $withoutDate] = $this->date($rest, $today, true);

        if (preg_match('/(알려|알림|리마인드|잊지)/u', $rest) && ($date || ! $wantsList || ($person && ! preg_match('/(생일|언제|번호)/u', $rest)))) {
            return [
                'action' => 'reminder',
                'date' => $date ? $date->toDateString() : null,
                'frequency' => $this->frequency($rest),
                'text' => $this->reminderTitle($withoutDate),
            ] + $base;
        }

        if (! $person && preg_match('/생일/u', $text)) {
            $month = null;
            if (preg_match('/(\d{1,2})\s*월/u', $text, $m) && $m[1] >= 1 && $m[1] <= 12) {
                $month = (int) $m[1];
            } elseif (preg_match('/이번\s*달/u', $text)) {
                $month = $today->month;
            } elseif (preg_match('/다음\s*달/u', $text)) {
                $month = $today->startOfMonth()->addMonth()->month;
            }

            return ['action' => 'birthdays', 'month' => $month] + $base;
        }

        if (preg_match('/(?:인물|연락처|사람)\S*\s*(?:추가|등록)\S*\s*(?:해\s*줘|줘)?\s*:?\s*(.*)$/u', $text, $m)) {
            $name = trim($m[1]) !== '' ? trim($m[1]) : trim(preg_replace('/(?:을|를)?\s*(?:새\s*)?(?:인물|연락처|사람).*$/u', '', $text));

            return ['action' => 'contact', 'text' => $name, 'people' => []];
        }

        if (! $person && preg_match('/(일정|다가오는|알림)/u', $text)) {
            return ['action' => 'upcoming'] + $base;
        }

        if ($person) {
            [$past, $withoutPast] = $this->date($rest, $today, false);
            $day = ($past ?? $today)->toDateString();

            if (preg_match('/(통화|전화)\S*\s*(했|함|하였|왔|옴)|(통화|전화)함/u', $rest)) {
                $about = trim(preg_replace('/^.*?(통화|전화)\S*(\s*(했|함|왔|옴)\S*)?[\s,.:]*/u', '', $withoutPast));

                return ['action' => 'call', 'date' => $day, 'text' => $about] + $base;
            }

            if (preg_match('/(만났|만남|먹었|먹음|갔|봤|놀았|다녀왔|마셨|했어|했다|했음)/u', $rest) && ! preg_match('/언제|\?/u', $rest)) {
                return ['action' => 'activity', 'date' => $day, 'text' => $this->activityTitle($withoutPast)] + $base;
            }

            if ($rest === '' || preg_match('/(생일|언제|보여|찾아|열어|정보|누구|마지막|번호|연락처|뭐|메모|알려)/u', $rest)) {
                return ['action' => 'find'] + $base;
            }
        }

        return null;
    }

    /**
     * 문장에 나온 인물을 찾는다. 같은 이름이 여럿이면 candidates에 모두 담는다.
     *
     * @return array{0: array<int, array{name: string, candidates: int[]}>, 1: string}
     */
    public function findPeople(string $text, array $people): array
    {
        $byName = [];
        foreach ($people as $id => $names) {
            foreach ($names as $name) {
                if (mb_strlen($name) >= 2) {
                    $byName[$name][$id] = $id;
                }
            }
        }
        uksort($byName, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $hits = [];
        $rest = $text;
        foreach ($byName as $name => $ids) {
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote((string) $name, '/')
                .'(?:이|씨|님|형|누나|언니|오빠|선배)?(?:한테서|한테|에게|께|이랑|랑|하고|와|과|가|은|는|을|를|의|도)?(?![\p{L}\p{N}])/iu';
            if (preg_match($pattern, $rest, $m)) {
                $hits[mb_strpos($text, $m[0])] = ['name' => (string) $name, 'candidates' => array_values($ids)];
                $rest = preg_replace($pattern, ' ', $rest, 1);
            }
        }
        ksort($hits);

        return [array_values($hits), $this->squash($rest)];
    }

    /**
     * @return array{0: CarbonImmutable|null, 1: string} 날짜와, 날짜 말을 뺀 문장
     */
    public function date(string $text, CarbonImmutable $today, bool $future): array
    {
        $today = $today->startOfDay();
        $suffix = '(?:\s*(?:에는|에|까지|날))?(?=\s|$|[,.:])';
        $try = function (string $regex, callable $make) use ($text, $suffix) {
            if (! preg_match('/'.$regex.$suffix.'/u', $text, $m)) {
                return null;
            }
            $date = $make($m);

            return $date ? [$date, $this->squash(str_replace($m[0], ' ', $text))] : null;
        };
        $make = function (?int $year, int $month, int $day) use ($today, $future) {
            $y = $year ?? $today->year;
            if (! checkdate($month, $day, $y)) {
                return null;
            }
            $date = CarbonImmutable::create($y, $month, $day, 0, 0, 0, $today->timezone);
            if ($year === null && $future && $date->lt($today)) {
                $date = $date->addYear();
            }
            if ($year === null && ! $future && $date->gt($today)) {
                $date = $date->subYear();
            }

            return $date;
        };
        // '2월 30일'처럼 없는 날짜는 다른 날로 짐작하지 않는다.
        if (preg_match('/(\d{1,2})\s*월\s*(\d{1,2})\s*일/u', $text, $m) && ! checkdate((int) $m[1] ?: 99, (int) $m[2], 2028)) {
            return [null, $text];
        }
        $words = ['오늘' => 0, '내일모레' => 2, '내일' => 1, '모레' => 2, '글피' => 3, '어제' => -1, '그저께' => -2, '그제' => -2, '엊그제' => -2];

        return $try('(\d{4})[-.\/년]\s*(\d{1,2})[-.\/월]\s*(\d{1,2})일?', fn ($m) => $make((int) $m[1], (int) $m[2], (int) $m[3]))
            ?? $try('(\d{1,2})\s*월\s*(\d{1,2})\s*일', fn ($m) => $make(null, (int) $m[1], (int) $m[2]))
            ?? $try('(?<!\d)(\d{1,2})\/(\d{1,2})', fn ($m) => $make(null, (int) $m[1], (int) $m[2]))
            ?? $try('다음\s*달\s*(\d{1,2})\s*일', function ($m) use ($today, $make) {
                $next = $today->startOfMonth()->addMonth();

                return $make($next->year, $next->month, (int) $m[1]);
            })
            ?? $try(self::NUM.'\s*(일|주일?|달|개월|년)\s*(뒤|후|전)', function ($m) use ($today) {
                $n = $this->number($m[1]) * ($m[3] === '전' ? -1 : 1);

                return match ($m[2]) {
                    '일' => $today->addDays($n),
                    '주', '주일' => $today->addWeeks($n),
                    '년' => $today->addYearsNoOverflow($n),
                    default => $today->addMonthsNoOverflow($n),
                };
            })
            ?? $try('(다다음\s*주|다음\s*주|이번\s*주|지난\s*주|저번\s*주)\s*([월화수목금토일])요일', function ($m) use ($today) {
                $weeks = ['다다음주' => 2, '다음주' => 1, '이번주' => 0, '지난주' => -1, '저번주' => -1][str_replace(' ', '', $m[1])];

                return $today->startOfWeek(CarbonImmutable::MONDAY)->addWeeks($weeks)->addDays(self::WEEKDAYS[$m[2]] - 1);
            })
            ?? $try('([월화수목금토일])요일', function ($m) use ($today, $future) {
                $diff = self::WEEKDAYS[$m[1]] - $today->dayOfWeekIso;
                if ($future) {
                    return $today->addDays($diff <= 0 ? $diff + 7 : $diff);
                }

                return $today->addDays($diff > 0 ? $diff - 7 : $diff);
            })
            ?? $try('(내일모레|엊그제|그저께|오늘|내일|모레|글피|어제|그제)', fn ($m) => $today->addDays($words[$m[1]]))
            ?? $try('다음\s*주', fn () => $today->startOfWeek(CarbonImmutable::MONDAY)->addWeek())
            ?? $try('다음\s*달', fn () => $today->startOfMonth()->addMonth())
            ?? $try('(\d{1,2})\s*일', function ($m) use ($today, $future) {
                $day = (int) $m[1];
                for ($i = 0; $i < 13; $i++) {
                    $month = $today->startOfMonth()->addMonths($future ? $i : -$i);
                    if ($day >= 1 && $day <= $month->daysInMonth) {
                        $date = $month->addDays($day - 1);
                        if ($future ? $date->gte($today) : $date->lte($today)) {
                            return $date;
                        }
                    }
                }

                return null;
            })
            ?? [null, $text];
    }

    private function duration(string $text): ?int
    {
        if (! preg_match('/'.self::NUM.'\s*(일|주일?|달|개월|년)/u', $text, $m)) {
            return null;
        }

        return $this->number($m[1]) * ['일' => 1, '주' => 7, '주일' => 7, '달' => 30, '개월' => 30, '년' => 365][$m[2]];
    }

    private function number(string $n): int
    {
        return self::NUMBERS[$n] ?? min((int) $n, 3650);
    }

    private function frequency(string $text): string
    {
        return match (true) {
            (bool) preg_match('/매년|해마다/u', $text) => 'year',
            (bool) preg_match('/매달|매월|달마다/u', $text) => 'month',
            (bool) preg_match('/매주|주마다/u', $text) => 'week',
            default => 'one_time',
        };
    }

    private function reminderTitle(string $text): string
    {
        $t = preg_replace('/매년|해마다|매달|매월|달마다|매주|주마다/u', ' ', $text);
        $t = preg_replace('/(알려|알림|리마인드|잊지).*$/u', '', $t);
        $t = $this->squash($t);
        $t = preg_replace('/(?:으)?라고$/u', '기', $t);
        $t = preg_replace('/하게$|하도록$/u', '하기', $t);

        return $t === '' ? '연락하기' : $t;
    }

    private function noteText(string $rest): string
    {
        if (preg_match('/메모\S*\s*(?:추가|남겨|적어|기록)?\s*(?:해\s*줘|줘)?\s*:\s*(.+)$/u', $rest, $m)) {
            return trim($m[1]);
        }
        $t = preg_replace('/메모(에다|에|를|로)?/u', ' ', $rest);
        $t = $this->squash($t);
        $t = preg_replace('/\s*(추가|남겨|적어|기록)(\s*해)?(\s*줘)?[.!]?$/u', '', ' '.$t);
        $t = preg_replace('/^\s*(추가|남겨|적어)(\s*해)?(\s*줘)?\s+/u', '', $t);

        return preg_replace('/(이라고|라고)$/u', '', trim($t));
    }

    private function activityTitle(string $text): string
    {
        $t = rtrim($text, '.! ');
        $t = preg_replace('/(먹|만나|만났|놀|다녀왔|마셨|했|갔|봤|먹었|놀았)(어|어요|다|음|습니다)?$/u', '$1', $t);
        $swap = ['먹었' => '먹음', '만났' => '만남', '놀았' => '놂', '다녀왔' => '다녀옴', '마셨' => '마심', '했' => '함', '갔' => '감', '봤' => '봄'];
        foreach ($swap as $from => $to) {
            $t = preg_replace('/'.$from.'$/u', $to, $t);
        }

        return $t === '' ? '만남' : $t;
    }

    private function squash(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
