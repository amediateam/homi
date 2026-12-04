<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\OwnerRequestAction;
use App\Enums\SourceDriver;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Requests\Api\V1\Owner\AnswerOwnerRequestRequest;
use App\Http\Requests\Api\V1\Personal\ListPersonalRequest;
use App\Http\Resources\Api\V1\OwnerRequestResource;
use App\Services\Requests\OwnerRequestList;
use App\Services\Requests\RequestAnswers;
use Illuminate\Http\JsonResponse;

/**
 * The requests on an owner's listing (WP-80 contract, WP-85): a cursor list, newest first, 20 a page by default, and
 * the owner's answer. The listing and the request are read through the caller's owner listings, so another owner's id
 * is `404 not_found` (`RequestIdorTest`). Works while the cabinet's switch is off (DEC-81). While
 * `sources.native_stubs` is on, `NativeOwnerStubs` answers the stub bodies of WP-80 instead.
 */
class OwnerRequestController extends ApiController
{
    public function __construct(private readonly OwnerRequestList $list, private readonly RequestAnswers $answers) {}

    public function index(ListPersonalRequest $request, string $id): JsonResponse
    {
        [$items, $next] = $this->list->page($this->signedInUser($request), $id, $request->cursor(), $request->limit());

        return $this->cursorPage(OwnerRequestResource::collection($items), $next, SourceDriver::Native);
    }

    public function answer(AnswerOwnerRequestRequest $request, string $id): JsonResponse
    {
        $action = $request->enum('action', OwnerRequestAction::class) ?? OwnerRequestAction::Give;
        $answered = $this->answers->answer($this->signedInUser($request), $id, $action);

        return $this->sourced(new OwnerRequestResource(OwnerRequestList::view($answered)), SourceDriver::Native);
    }
}
