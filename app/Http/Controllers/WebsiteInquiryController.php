<?php

namespace App\Http\Controllers;

use App\Http\Requests\WebsiteMessageRequest;
use App\Models\WebsiteMailbox;
use App\Support\WebsiteInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebsiteInquiryController extends Controller
{
    public function __construct(private WebsiteInbox $inbox) {}

    public function status(): JsonResponse
    {
        $sales = WebsiteMailbox::query()->where('address', WebsiteMailbox::ADDRESS)
            ->whereNotNull('verified_at')->where('sync_failed', false)->exists();

        return response()->json(['enabled' => true, 'mail' => $sales ? WebsiteMailbox::ADDRESS : null]);
    }

    public function show(Request $request): JsonResponse
    {
        $thread = $this->inbox->visitor($request->attributes->get('visitor_hash'));

        return response()->json($this->inbox->forVisitor($thread, $request->header('X-Conversation-Version')));
    }

    public function start(WebsiteMessageRequest $request): JsonResponse
    {
        return $this->storeMessage($request, true);
    }

    public function store(WebsiteMessageRequest $request): JsonResponse
    {
        return $this->storeMessage($request, false);
    }

    private function storeMessage(WebsiteMessageRequest $request, bool $start): JsonResponse
    {
        $thread = $this->inbox->receive($request->attributes->get('visitor_hash'), $request->validated(), $start);

        return response()->json($this->inbox->forVisitor($thread), $start ? 201 : 200);
    }
}
