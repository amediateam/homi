<?php

namespace App\Telegram\Handlers\Requests;

use App\Exceptions\Requests\RequestAnswerClosed;
use App\Listeners\Notices\FollowOwnerAnswer;
use App\Services\Requests\RequestAnswers;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RequestMessageRenderer;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final readonly class RequestAnswerCallback implements CallbackHandler
{
    public function __construct(private RequestAnswers $answers) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return $ctx->messageId !== null && $payload->action === 'rq' && count($payload->args) === 2
            && Str::isUlid($payload->args[0]) && isset(RequestMessageRenderer::ACTIONS[$payload->args[1]]);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        [$id, $action] = $payload->args;

        try {
            $this->answers->answer($ctx->user, $id, RequestMessageRenderer::ACTIONS[$action]);
        } catch (ModelNotFoundException) {
            return StaleCallbackHandler::replies($ctx->locale, removeKeyboard: false);
        } catch (RequestAnswerClosed) {
            FollowOwnerAnswer::refreshOwners([$id], $ctx->user->id, $ctx->messageId);

            return [new Alert(BotText::plain('requests.answer_closed', [], $ctx->locale))];
        }

        return [new SilentAnswer];
    }
}
