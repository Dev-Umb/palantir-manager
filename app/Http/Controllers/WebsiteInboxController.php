<?php

namespace App\Http\Controllers;

use App\Integrations\Feishu\SalesMailbox;
use App\Models\WebsiteInquiry;
use App\Models\WebsiteMailbox;
use App\Support\WebsiteInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteInboxController extends Controller
{
    public function __construct(private WebsiteInbox $inbox, private SalesMailbox $sales) {}

    public function index(Request $request): Response|\Illuminate\Http\Response
    {
        if ($request->header('X-Inertia')) {
            return Inertia::location(route('website.inbox.index'));
        }
        Inertia::setRootView('website-inquiries');

        return Inertia::render('WebsiteInquiries/Index', [
            'base' => route('website.inbox.index', [], false),
        ]);
    }

    public function threads(Request $request): JsonResponse
    {
        $data = $request->validate([
            'filter' => ['nullable', Rule::in(['all', 'unread', 'chat', 'rfq', 'email', 'closed'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'reference' => ['nullable', 'string', 'max:24', 'regex:/\A[a-zA-Z0-9-]+\z/'],
        ]);
        $filter = $data['filter'] ?? 'all';
        $query = WebsiteInquiry::query()->with('latestMessage');
        if ($filter === 'closed') {
            $query->whereNotNull('closed_at');
        } elseif ($filter === 'unread') {
            $query->where('unread', true);
        } elseif ($filter !== 'all') {
            $query->where('channel', $filter);
        }
        if ($data['reference'] ?? null) {
            $query->where('reference', strtoupper($data['reference']));
        }
        $result = $query->orderByDesc('last_activity_at')->orderByDesc('id')->simplePaginate(30);
        $mailbox = WebsiteMailbox::sales();

        return response()->json([
            'threads' => $result->getCollection()->map(fn (WebsiteInquiry $thread) => $this->inbox->summary($thread) + [
                'excerpt' => Str::limit(Str::squish($thread->latestMessage?->body ?? ''), 96),
                'latest' => $thread->latestMessage?->id,
                'delivery' => $thread->latestMessage?->delivery,
            ]),
            'has_more' => $result->hasMorePages(),
            'unread' => WebsiteInquiry::query()->where('unread', true)->count(),
            'mailbox' => [
                'address' => WebsiteMailbox::ADDRESS,
                'connected' => (bool) $mailbox, 'verified' => (bool) $mailbox?->verified_at,
                'synced_at' => $mailbox?->synced_at?->toISOString(),
                'failed' => $mailbox?->sync_failed ?? false,
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $input = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);

        return response()->json($this->inbox->detail(WebsiteInquiry::query()->findOrFail($id), $input['before'] ?? null));
    }

    public function read(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['through' => ['required', 'integer', 'min:1']]);
        WebsiteInquiry::query()->whereKey($id)->where('unread', true)
            ->whereHas('messages', fn ($q) => $q->whereKey($data['through']))
            ->whereDoesntHave('messages', fn ($q) => $q->where('id', '>', $data['through']))
            ->update(['unread' => false]);

        return response()->json(['ok' => true]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $input = $request->validate(['closed' => ['required', 'boolean']]);
        $thread = WebsiteInquiry::query()->findOrFail($id);
        $thread->update(['closed_at' => $input['closed'] ? now() : null]);

        return response()->json($this->inbox->detail($thread));
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000', 'not_regex:/\x00/'],
            'request_id' => ['required', 'uuid'],
            'channel' => ['required', Rule::in(['online', 'email'])],
            'to' => ['prohibited'],
        ]);
        $message = $this->inbox->respond($id, $request->user()->id, $data['message'], $data['request_id'], $data['channel']);
        $this->sales->deliver($message);

        return response()->json(['delivery' => $message->delivery, 'thread' => $this->inbox->detail($message->inquiry)]);
    }

    public function connect(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        $data = $request->validate(['password' => ['required', 'string', 'max:256'], 'address' => ['prohibited']]);
        $connected = $this->sales->connect($data['password']);

        return response()->json(['ok' => $connected], $connected ? 200 : 422);
    }

    public function sync(): JsonResponse
    {
        $result = $this->sales->sync();

        return response()->json($result, $result['ok'] ? 200 : 503);
    }
}
