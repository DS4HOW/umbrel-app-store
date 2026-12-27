<?php

namespace App\Services\Analyst;

use App\Models\User\User;
use Carbon\CarbonImmutable;
use App\Models\Contact\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/** 로그인한 계정의 인물과 마지막 연락일을 모아 준다. */
class ContactBook
{
    private ?Collection $contacts = null;
    private ?array $last = null;

    public function __construct(private User $user)
    {
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->user->timezone ?: config('app.timezone'))->startOfDay();
    }

    /** 가족 칸에만 적힌 인물(partial)과 '나'도 들어 있다. */
    public function all(): Collection
    {
        return $this->contacts ??= Contact::where('account_id', $this->user->account_id)
            ->active()->with(['tags', 'birthdate', 'avatarPhoto'])->get()->keyBy('id');
    }

    public function real(): Collection
    {
        return $this->all()->filter(fn ($c) => ! $c->is_partial && $c->id !== $this->user->me_contact_id);
    }

    public function find(int $id): ?Contact
    {
        return $this->all()->get($id);
    }

    /** @return array<int, string[]> */
    public function names(): array
    {
        return $this->real()->map(function ($c) {
            $first = trim((string) $c->first_name);
            $last = trim((string) $c->last_name);
            $names = [$first, $last.$first, $first.$last, trim("$last $first"), trim("$first $last"), trim((string) $c->nickname)];
            // 성까지 이름 칸에 적은 세 글자 한글 이름은 '민수'로도 부를 수 있게 한다.
            if (preg_match('/^\p{Hangul}{3}$/u', $first) && $last === '') {
                $names[] = mb_substr($first, 1);
            }

            return array_values(array_unique(array_filter($names)));
        })->all();
    }

    /** 통화·활동·대화 중 가장 최근 날짜. 앞으로의 날짜는 세지 않는다. */
    public function lastContact(int $id): ?CarbonImmutable
    {
        if ($this->last === null) {
            $this->last = [];
            $account = $this->user->account_id;
            $end = $this->today()->endOfDay()->toDateTimeString();
            $rows = DB::table('calls')->where('account_id', $account)->where('called_at', '<=', $end)
                ->groupBy('contact_id')->selectRaw('contact_id, max(called_at) as d')->get()
                ->concat(DB::table('activities')->join('activity_contact', 'activities.id', '=', 'activity_contact.activity_id')
                    ->where('activities.account_id', $account)->where('happened_at', '<=', $end)
                    ->groupBy('contact_id')->selectRaw('contact_id, max(happened_at) as d')->get())
                ->concat(DB::table('conversations')->where('account_id', $account)->where('happened_at', '<=', $end)
                    ->groupBy('contact_id')->selectRaw('contact_id, max(happened_at) as d')->get());
            foreach ($rows as $row) {
                $day = substr((string) $row->d, 0, 10);
                $this->last[$row->contact_id] = max($this->last[$row->contact_id] ?? '', $day);
            }
        }

        return isset($this->last[$id]) ? CarbonImmutable::parse($this->last[$id], $this->today()->timezone) : null;
    }

    /** 최근 1년 동안 연락한 횟수를 이번 주부터 거꾸로 52주로 센다. */
    public function weeks(int $id): array
    {
        $today = $this->today();
        $from = $today->subDays(363)->toDateTimeString();
        $end = $today->endOfDay()->toDateTimeString();
        $account = $this->user->account_id;
        $days = DB::table('calls')->where('account_id', $account)->where('contact_id', $id)->whereBetween('called_at', [$from, $end])->pluck('called_at')
            ->concat(DB::table('activities')->join('activity_contact', 'activities.id', '=', 'activity_contact.activity_id')
                ->where('activities.account_id', $account)->where('contact_id', $id)->whereBetween('happened_at', [$from, $end])->pluck('happened_at'))
            ->concat(DB::table('conversations')->where('account_id', $account)->where('contact_id', $id)->whereBetween('happened_at', [$from, $end])->pluck('happened_at'));
        $weeks = array_fill(0, 52, 0);
        foreach ($days as $day) {
            $ago = (int) CarbonImmutable::parse(substr((string) $day, 0, 10), $today->timezone)->diffInDays($today);
            $weeks[min(51, intdiv($ago, 7))]++;
        }

        return $weeks;
    }

    public function daysSince(int $id): ?int
    {
        $last = $this->lastContact($id);

        return $last ? (int) $last->diffInDays($this->today()) : null;
    }

    /** 한글 이름은 성과 이름을 붙여 쓴다. */
    public function name(Contact $contact): string
    {
        $first = trim((string) $contact->first_name);
        $last = trim((string) $contact->last_name);

        return preg_match('/^\p{Hangul}+$/u', $first.$last) ? $last.$first : trim($contact->name);
    }

    /** 올린 사진을 대표로 정했을 때만 주소를 준다. Monica가 만든 기본 그림은 쓰지 않는다. */
    public function face(Contact $contact): ?string
    {
        return $contact->avatar_source === 'photo' && $contact->avatarPhoto ? $contact->avatarPhoto->url() : null;
    }

    public function label(Contact $contact): string
    {
        return $contact->tags->first()->name ?? $contact->job ?? $contact->company ?? '';
    }

    public function birthday(Contact $contact): ?string
    {
        $b = $contact->birthdate;
        if (! $b || $b->is_age_based) {
            return null;
        }

        return ($b->is_year_unknown ? '' : $b->date->format('Y년 ')).$b->date->format('n월 j일');
    }

    public function nextBirthday(Contact $contact): ?CarbonImmutable
    {
        $b = $contact->birthdate;
        if (! $b || $b->is_age_based) {
            return null;
        }
        $today = $this->today();
        for ($y = $today->year; $y <= $today->year + 8; $y++) {
            // 2월 29일 생일은 평년에 28일로 본다.
            $day = min($b->date->day, CarbonImmutable::create($y, $b->date->month, 1)->daysInMonth);
            $date = CarbonImmutable::create($y, $b->date->month, $day, 0, 0, 0, $today->timezone);
            if ($date->gte($today)) {
                return $date;
            }
        }

        return null;
    }
}
