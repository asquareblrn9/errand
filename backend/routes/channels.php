<?php

declare(strict_types=1);

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast channel authorisation
|--------------------------------------------------------------------------
|
| Clients subscribe to private channels via POST /api/broadcasting/auth
| with their Sanctum bearer token (see bootstrap/app.php).
|
*/

// Chat: only the requester and errander of the conversation.
Broadcast::channel('conversation.{conversationId}', function (User $user, string $conversationId): bool {
    return Conversation::whereKey($conversationId)
        ->where(fn ($q) => $q->where('requester_id', $user->id)->orWhere('errander_id', $user->id))
        ->exists();
});
