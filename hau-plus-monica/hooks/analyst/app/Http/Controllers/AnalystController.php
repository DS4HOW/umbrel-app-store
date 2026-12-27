<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use App\Models\Contact\Contact;
use Illuminate\Validation\Rule;
use App\Services\Task\CreateTask;
use App\Services\Account\Photo\UploadPhoto;
use App\Services\Contact\Avatar\UpdateAvatar;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Services\Analyst\LocalModel;
use App\Services\Analyst\ContactBook;
use App\Services\Analyst\CommandParser;
use App\Services\Contact\Tag\AssociateTag;
use App\Services\Contact\Call\CreateCall;
use App\Models\Relationship\Relationship;
use App\Models\Relationship\RelationshipType;
use App\Services\Contact\Contact\CreateContact;
use App\Services\Contact\Reminder\CreateReminder;
use App\Services\Contact\Relationship\CreateRelationship;
use App\Services\Account\Activity\Activity\CreateActivity;

class AnalystController extends Controller
{
    private const TITLES = [
        'reminder' => '알림 추가', 'note' => '메모 추가', 'task' => '할 일 추가', 'call' => '통화 기록',
        'activity' => '활동 기록', 'tag' => '태그 추가', 'relate' => '관계 연결', 'contact' => '인물 추가',
    ];

    private const RELATION_NAMES = [
        'bestfriend' => '절친', 'friend' => '친구', 'sibling' => '형제자매', 'cousin' => '사촌', 'colleague' => '동료',
        'partner' => '연인', 'spouse' => '배우자', 'date' => '데이트 상대', 'lover' => '연인', 'inlovewith' => '짝사랑', 'lovedby' => '짝사랑',
        'ex' => '전 연인', 'parent' => '부모', 'child' => '자녀', 'grandparent' => '조부모', 'grandchild' => '손주',
        'uncle' => '삼촌·이모', 'nephew' => '조카', 'godfather' => '대부모', 'godson' => '대자녀', 'boss' => '상사',
        'subordinate' => '부하 직원', 'mentor' => '멘토', 'protege' => '멘티',
    ];

    public function index()
    {
        $book = $this->book();
        $real = $book->real();
        $max = config('analyst.max_nodes');
        $shown = $real->sortByDesc(fn ($c) => optional($book->lastContact($c->id))->toDateString() ?? '')->take($max);
        $me = auth()->user()->me_contact_id;

        $edges = [];
        $partial = [];
        $relations = Relationship::where('account_id', auth()->user()->account_id)->with('relationshipType')->get();
        foreach ($relations as $r) {
            // 관계는 양방향으로 두 줄 저장되므로 한 줄로 합친다.
            $a = min($r->contact_is, $r->of_contact);
            $b = max($r->contact_is, $r->of_contact);
            if ($a === $b || isset($edges["$a-$b"])) {
                continue;
            }
            foreach ([[$a, $b], [$b, $a]] as [$x, $y]) {
                $c = $book->find($x);
                if ($c && $c->is_partial && $shown->has($y)) {
                    $partial[$x] = $c;
                }
            }
            $edges["$a-$b"] = ['a' => $a, 'b' => $b, 'name' => $this->relationName($r->relationshipType)];
        }

        $nodes = $shown->concat($partial)->map(fn ($c) => [
            'id' => $c->id,
            'name' => $book->name($c),
            'label' => $book->label($c),
            'photo' => $book->face($c),
            'days' => $book->daysSince($c->id),
            'partial' => (bool) $c->is_partial,
        ])->values();
        $ids = $nodes->pluck('id')->flip();
        $toId = fn ($id) => $id === $me ? 0 : $id;
        $edges = collect($edges)->map(fn ($e) => ['a' => $toId($e['a']), 'b' => $toId($e['b']), 'name' => $e['name']])
            ->filter(fn ($e) => ($e['a'] === 0 || $ids->has($e['a'])) && ($e['b'] === 0 || $ids->has($e['b'])))->values();

        return view('analyst.index', [
            'nodes' => $nodes,
            'edges' => $edges,
            'hidden' => $real->count() - $shown->count(),
            'aiOn' => app(LocalModel::class)->enabled(),
        ]);
    }

    public function person(int $id): JsonResponse
    {
        $book = $this->book();
        $contact = $book->find($id);
        abort_if(! $contact, 404);

        return response()->json($this->personCard($book, $contact));
    }

    public function uploadPhoto(Request $request, int $id): JsonResponse
    {
        $contact = $this->realContact($id);
        $request->validate(['photo' => 'required|file|mimes:jpg,jpeg,png,webp,gif|max:'.config('monica.max_upload_size')]);
        $photo = app(UploadPhoto::class)->execute([
            'account_id' => $contact->account_id, 'contact_id' => $contact->id, 'photo' => $request->file('photo'),
        ]);
        // 대표 사진이 아직 없을 때만 새 사진을 얼굴로 쓴다.
        if ($contact->avatar_source !== 'photo') {
            $this->setFace($contact, $photo->id);
        }

        return $this->person($id);
    }

    public function choosePhoto(int $id, int $photo): JsonResponse
    {
        $contact = $this->realContact($id);
        abort_unless($contact->photos()->where('photos.id', $photo)->exists(), 404);
        $this->setFace($contact, $photo);

        return $this->person($id);
    }

    public function command(Request $request, CommandParser $parser, LocalModel $model): JsonResponse
    {
        $input = $request->validate([
            'text' => 'required|string|max:500',
            'picks' => 'nullable|array|max:2',
            'picks.*' => 'integer',
        ]);
        $book = $this->book();
        $names = $book->names();
        $intent = $parser->parse($input['text'], $book->today(), $names);

        if (! $intent) {
            if (! $model->enabled()) {
                return $this->say('무슨 뜻인지 모르겠어요. "도움말"이라고 치면 할 수 있는 명령을 보여 드려요.');
            }
            $answer = $model->interpret($input['text'], $book->today()->format('Y-m-d (D)'), array_map(fn ($n) => $n[0], array_values($names)));
            if (! $answer) {
                return $this->say('로컬 AI에 연결하지 못했어요. Ollama가 켜져 있는지 확인해 주세요. "도움말"에 나오는 명령은 AI 없이도 돼요.');
            }
            $intent = $this->fromModel($answer, $parser, $book, $names, $input['text']);
        }

        return $this->respond($intent, $book, array_map('intval', $input['picks'] ?? []));
    }

    /** 확인 카드에서 '저장'을 눌렀을 때만 온다. 화면에서 온 값은 여기서 다시 검사한다. */
    public function execute(Request $request): JsonResponse
    {
        $account = auth()->user()->account_id;
        $person = Rule::exists('contacts', 'id')->where('account_id', $account)->where('is_active', true)->whereNull('deleted_at');
        $needsPerson = Rule::requiredIf(! in_array($request->input('action'), ['task', 'contact'], true));
        $d = $request->validate([
            'action' => ['required', Rule::in(array_keys(self::TITLES))],
            'person' => [$needsPerson, 'nullable', 'integer', $person],
            'other' => ['required_if:action,relate', 'nullable', 'integer', 'different:person', $person],
            'date' => ['required_if:action,reminder,call,activity', 'nullable', 'date_format:Y-m-d'],
            'text' => ['required_if:action,reminder,note,task,activity,tag,relate,contact', 'nullable', 'string', 'max:2000'],
            'frequency' => ['nullable', Rule::in(['one_time', 'week', 'month', 'year'])],
        ]);
        $base = ['account_id' => $account, 'contact_id' => $d['person'] ?? null];
        $text = $d['text'] ?? '';

        DB::transaction(function () use ($d, $base, $text, $account) {
            switch ($d['action']) {
                case 'reminder':
                    app(CreateReminder::class)->execute($base + [
                        'initial_date' => $d['date'], 'frequency_type' => $d['frequency'] ?? 'one_time',
                        'frequency_number' => 1, 'title' => $text,
                    ]);
                    break;
                case 'note':
                    Contact::where('account_id', $account)->findOrFail($d['person'])
                        ->notes()->create(['account_id' => $account, 'body' => $text]);
                    break;
                case 'task':
                    app(CreateTask::class)->execute($base + ['title' => $text]);
                    break;
                case 'call':
                    app(CreateCall::class)->execute($base + ['called_at' => $d['date'], 'content' => $text ?: null]);
                    break;
                case 'activity':
                    app(CreateActivity::class)->execute([
                        'account_id' => $account, 'summary' => $text, 'happened_at' => $d['date'], 'contacts' => [$d['person']],
                    ]);
                    break;
                case 'tag':
                    app(AssociateTag::class)->execute($base + ['name' => $text]);
                    break;
                case 'relate':
                    $type = RelationshipType::where('account_id', $account)->where('name', $text)->firstOrFail();
                    app(CreateRelationship::class)->execute([
                        'account_id' => $account, 'contact_is' => $d['person'], 'of_contact' => $d['other'], 'relationship_type_id' => $type->id,
                    ]);
                    break;
                case 'contact':
                    app(CreateContact::class)->execute([
                        'account_id' => $account, 'author_id' => auth()->id(), 'first_name' => mb_substr($text, 0, 100),
                        'is_birthdate_known' => false, 'is_deceased' => false, 'is_deceased_date_known' => false,
                    ]);
                    break;
            }
        });

        return response()->json([
            'type' => 'done', 'text' => '저장했어요.', 'person' => isset($d['person']) ? (int) $d['person'] : null,
            'reload' => in_array($d['action'], ['relate', 'contact', 'tag'], true),
        ]);
    }

    private function respond(array $i, ContactBook $book, array $picks): JsonResponse
    {
        switch ($i['action']) {
            case 'help':
                return $this->list('이렇게 말해 보세요.', collect([
                    '1월 8일에 민수한테 연락하라고 알려줘', '민수 메모 추가: 매운 음식 좋아함', '어제 민수랑 통화했어',
                    '토요일에 민수랑 저녁 먹었어', '할 일 추가: 선물 사기', '한 달 넘게 연락 안 한 사람', '다음 달 생일',
                    '다가오는 알림', '민수 보여줘', '민수랑 서연이 친구로 연결해줘', '민수 태그 동아리 추가', '민수 사진 올리기', '인물 추가: 홍길동',
                ])->map(fn ($t) => ['title' => $t, 'example' => true]));

            case 'no_contact':
                $days = max(1, $i['days'] ?: 30);
                $all = $book->real()->filter(fn ($c) => ! $c->is_dead);
                $late = $all->filter(fn ($c) => ($book->daysSince($c->id) ?? -1) >= $days)->sortByDesc(fn ($c) => $book->daysSince($c->id));
                $never = $all->filter(fn ($c) => $book->daysSince($c->id) === null)->count();
                $text = $late->isEmpty() ? "{$days}일 넘게 연락 안 한 사람은 없어요." : "{$late->count()}명이에요.";

                return $this->list($text.($never ? " 연락 기록이 아예 없는 사람은 {$never}명이에요." : ''),
                    $late->take(20)->map(fn ($c) => ['title' => $book->name($c), 'meta' => $book->daysSince($c->id).'일', 'person' => $c->id]));

            case 'birthdays':
                $limit = $book->today()->addDays(60);
                $month = $i['month'] ?? null;
                $rows = $book->real()->filter(fn ($c) => ! $c->is_dead && $book->nextBirthday($c))
                    ->map(fn ($c) => [$c, $book->nextBirthday($c)])
                    ->filter(fn ($r) => $month ? $r[0]->birthdate->date->month === $month : $r[1]->lte($limit))
                    ->sortBy(fn ($r) => $month ? $r[0]->birthdate->date->day : $r[1]->timestamp);
                $when = $month ? "{$month}월" : '앞으로 60일';

                return $this->list($rows->isEmpty() ? "{$when} 안에 생일인 사람이 없어요." : "{$when} 생일이에요.",
                    $rows->map(fn ($r) => ['title' => $book->name($r[0]), 'meta' => $r[0]->birthdate->date->format('n월 j일'), 'person' => $r[0]->id]));

            case 'upcoming':
                $rows = $this->reminders($book, null, 20);

                return $this->list($rows->isEmpty() ? '다가오는 알림이 없어요.' : '다가오는 알림이에요.', $rows->map(fn ($r) => [
                    'title' => $book->name($r->reminder->contact).', '.$this->reminderTitle($r->reminder),
                    'meta' => CarbonImmutable::parse($r->planned_date)->format('n월 j일'), 'person' => $r->reminder->contact_id,
                ]));

            case 'tasks':
                $rows = auth()->user()->account->tasks()->with('contact')->where('completed', false)->latest()->limit(20)->get();

                return $this->list($rows->isEmpty() ? '남은 할 일이 없어요.' : '남은 할 일이에요.',
                    $rows->map(fn ($t) => ['title' => $t->title, 'meta' => $t->contact ? $book->name($t->contact) : null, 'person' => $t->contact_id]));

            case 'refuse':
                return $this->say('지우거나 고치는 일은 실수를 막으려고 AI로는 안 해요. 인물의 "기록 전체 보기"에서 직접 해 주세요.');

            case 'unknown':
                return $this->say('무슨 뜻인지 모르겠어요. "도움말"이라고 치면 할 수 있는 명령을 보여 드려요.');
        }

        // 여기부터는 인물이 필요한 명령이다.
        $chosen = [];
        $need = $i['action'] === 'relate' ? 2 : 1;
        foreach (array_slice($i['people'] ?? [], 0, $need) as $p) {
            $ids = $p['candidates'];
            $picked = array_values(array_intersect($ids, $picks));
            if (count($ids) > 1 && ! $picked) {
                return response()->json([
                    'type' => 'choose', 'text' => "'{$p['name']}' 이름을 쓰는 사람이 여러 명이에요. 누구예요?", 'picks' => $picks,
                    'items' => array_map(fn ($id) => ['id' => $id, 'title' => $book->name($book->find($id)), 'meta' => $book->label($book->find($id))], $ids),
                ]);
            }
            $chosen[] = $book->find($picked[0] ?? $ids[0]);
        }
        $person = $chosen[0] ?? null;
        $text = mb_substr(trim($i['text'] ?? ''), 0, 2000);

        if (! $person && ! in_array($i['action'], ['task', 'contact'], true)) {
            return $this->say($i['action'] === 'reminder'
                ? '누구에 대한 알림인지 이름을 함께 적어 주세요. 사람과 상관없는 일은 "할 일 추가: 내용"으로 남길 수 있어요.'
                : '저장된 인물 중에 그 이름을 찾지 못했어요. 이름을 다시 확인해 주세요.');
        }

        if ($i['action'] === 'photo') {
            return response()->json(['type' => 'photo'] + $this->personCard($book, $person));
        }
        if ($i['action'] === 'find') {
            return response()->json(['type' => 'person'] + $this->personCard($book, $person));
        }
        if ($i['action'] === 'relate') {
            if (count($chosen) < 2 || $chosen[0]->id === $chosen[1]->id) {
                return $this->say('연결할 두 사람의 이름을 모두 적어 주세요.');
            }
            $exists = Relationship::where('account_id', auth()->user()->account_id)
                ->where('contact_is', $chosen[0]->id)->where('of_contact', $chosen[1]->id)->with('relationshipType')->first();
            if ($exists) {
                return $this->say('두 사람은 이미 '.$this->relationName($exists->relationshipType).' 관계로 연결돼 있어요.');
            }
            $text = isset(self::RELATION_NAMES[$text]) ? $text : (CommandParser::RELATIONS[$text] ?? 'friend');
        }
        if ($i['action'] === 'reminder') {
            if (empty($i['date'])) {
                return $this->say('언제 알릴지 날짜를 함께 적어 주세요. 예: "1월 8일에", "3일 뒤에", "다음 주 금요일에"');
            }
            if ($i['date'] < $book->today()->toDateString()) {
                return $this->say('이미 지난 날짜예요. 앞으로의 날짜로 다시 적어 주세요.');
            }
        }
        if (in_array($i['action'], ['call', 'activity'], true) && $i['date'] > $book->today()->toDateString()) {
            return $this->say('아직 오지 않은 날짜예요. 앞으로의 일은 "알려줘"로 알림을 만들 수 있어요.');
        }
        if ($text === '' && $i['action'] !== 'call') {
            return $this->say('저장할 내용을 함께 적어 주세요. 예: "'.($person ? $book->name($person).' 메모 추가: 매운 음식 좋아함' : '할 일 추가: 선물 사기').'"');
        }

        $repeat = ['year' => '매년 ', 'month' => '매달 ', 'week' => '매주 '][$i['frequency'] ?? ''] ?? '';
        $rows = array_values(array_filter([
            $person ? ['인물', $i['action'] === 'relate' ? $book->name($chosen[0]).', '.$book->name($chosen[1]) : $book->name($person)] : null,
            ! empty($i['date']) ? ['날짜', $repeat.$this->koreanDate($i['date'])] : null,
            $text !== '' ? [['relate' => '관계', 'tag' => '태그', 'contact' => '이름'][$i['action']] ?? '내용', $i['action'] === 'relate' ? self::RELATION_NAMES[$text] : $text] : null,
        ]));

        return response()->json([
            'type' => 'confirm', 'title' => self::TITLES[$i['action']], 'rows' => $rows,
            'payload' => array_filter([
                'action' => $i['action'], 'person' => $person->id ?? null, 'other' => $chosen[1]->id ?? null,
                'date' => $i['date'] ?? null, 'text' => $text, 'frequency' => $i['frequency'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''),
        ]);
    }

    /** 모델의 답도 그대로 믿지 않고, 이름은 저장된 인물과, 날짜는 우리가 읽은 값과 맞춰 본다. */
    private function fromModel(array $a, CommandParser $parser, ContactBook $book, array $names, string $text): array
    {
        [$people] = $parser->findPeople($text, $names);
        if (! $people) {
            [$people] = $parser->findPeople(implode(' ', $a['people']), $names);
        }
        $past = in_array($a['action'], ['call', 'activity'], true);
        [$date] = $parser->date($text, $book->today(), ! $past);
        $day = $date ? $date->toDateString() : null;
        if (! $day && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $a['date'], $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $day = $a['date'];
        }
        if (! $day && $past) {
            $day = $book->today()->toDateString();
        }
        // 사람과 앞날이 함께 있는 할 일은 날짜를 잃지 않게 알림으로 바꾼다.
        if ($a['action'] === 'task' && $people && $day > $book->today()->toDateString()) {
            $a['action'] = 'reminder';
        }
        if (! $past && $a['action'] !== 'reminder') {
            $day = null;
        }

        return ['action' => $a['action'], 'people' => $people, 'date' => $day, 'text' => $a['text'], 'days' => $a['days'], 'frequency' => null];
    }

    private function realContact(int $id): Contact
    {
        $contact = $this->book()->find($id);
        abort_if(! $contact || $contact->is_partial, 404);

        return $contact;
    }

    private function setFace(Contact $contact, int $photo): void
    {
        app(UpdateAvatar::class)->execute([
            'account_id' => $contact->account_id, 'contact_id' => $contact->id, 'source' => 'photo', 'photo_id' => $photo,
        ]);
    }

    private function personCard(ContactBook $book, Contact $c): array
    {
        $next = $this->reminders($book, $c->id, 1)->first();
        $activity = $c->activities()->orderByDesc('happened_at')->first();
        $note = $c->notes()->latest()->first();
        $last = $book->lastContact($c->id);
        $relations = Relationship::where('account_id', $c->account_id)->where('of_contact', $c->id)->with(['relationshipType', 'contactIs'])->limit(12)->get();
        $owner = $c->is_partial ? $c->getRelatedRealContact() : null;

        return [
            'id' => $c->id,
            'name' => $book->name($c),
            'label' => $book->label($c),
            'photo' => $book->face($c),
            'photos' => $c->photos()->latest('photos.id')->limit(12)->get()->map(fn ($p) => [
                'id' => $p->id, 'url' => $p->url(), 'face' => $c->avatar_source === 'photo' && $c->avatar_photo_id === $p->id,
            ]),
            'canUpload' => ! $c->is_partial,
            'last' => $last ? $this->koreanDate($last->toDateString()).', '.($book->daysSince($c->id) ? $book->daysSince($c->id).'일 전' : '오늘') : null,
            'weeks' => $book->weeks($c->id),
            'birthday' => $book->birthday($c),
            'work' => implode(', ', array_filter([$c->company, $c->job])) ?: null,
            'reminder' => $next ? $this->koreanDate(substr($next->planned_date, 0, 10)).', '.$this->reminderTitle($next->reminder) : null,
            'relations' => $relations->filter(fn ($r) => $r->contactIs)->map(fn ($r) => $book->name($r->contactIs).' ('.$this->relationName($r->relationshipType).')')->values(),
            'activity' => $activity ? ['date' => $this->koreanDate($activity->happened_at->toDateString()), 'text' => trim($activity->summary.'. '.$activity->description)] : null,
            'note' => $note ? mb_strimwidth($note->body, 0, 300, '…') : null,
            'url' => route('people.show', $owner ?? $c),
        ];
    }

    private function reminders(ContactBook $book, ?int $contact, int $limit)
    {
        return auth()->user()->account->reminderOutboxes()->with('reminder.contact')
            ->where('user_id', auth()->id())->where('nature', 'reminder')
            ->where('planned_date', '>=', $book->today()->toDateString())
            ->whereHas('reminder', fn ($q) => $contact ? $q->where('contact_id', $contact) : $q)
            ->orderBy('planned_date')->limit($limit)->get()
            ->filter(fn ($r) => $r->reminder && $r->reminder->contact)->values();
    }

    /** Monica가 만든 생일 알림은 영어 제목이라 짧게 바꿔 보여 준다. */
    private function reminderTitle($reminder): string
    {
        return $reminder->isBirthdayReminder() ? '생일' : $reminder->title;
    }

    private function relationName(?RelationshipType $type): string
    {
        return $type ? (self::RELATION_NAMES[$type->name] ?? $type->name) : '관계';
    }

    private function koreanDate(string $date): string
    {
        $d = CarbonImmutable::parse($date);

        return ($d->year === now()->year ? '' : $d->year.'년 ').$d->format('n월 j일');
    }

    private function say(string $text): JsonResponse
    {
        return response()->json(['type' => 'say', 'text' => $text]);
    }

    private function list(string $text, $items): JsonResponse
    {
        return response()->json(['type' => 'list', 'text' => $text, 'items' => collect($items)->values()]);
    }

    private function book(): ContactBook
    {
        return new ContactBook(auth()->user());
    }
}
