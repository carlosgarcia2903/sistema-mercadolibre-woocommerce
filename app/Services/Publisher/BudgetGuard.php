<?php

namespace App\Services\Publisher;

use App\Models\PublisherConversation;
use App\Models\PublisherMessage;

class BudgetGuard
{
    /** Se llama antes de cada request a la API: nunca se gasta pasado el tope. */
    public function assertCanSpend(PublisherConversation $conversation): void
    {
        $daily = (float) config('publisher.daily_budget_usd');
        $perConversation = (float) config('publisher.conversation_budget_usd');

        $today = (float) PublisherMessage::where('created_at', '>=', now()->startOfDay())->sum('cost_usd');
        if ($daily > 0 && $today >= $daily) {
            throw new BudgetExceededException(sprintf(
                'Se alcanzó el tope diario de IA (US$ %.2f gastados de US$ %.2f). Sube PUBLISHER_DAILY_BUDGET_USD o espera a mañana.',
                $today, $daily
            ));
        }

        $spent = $conversation->costUsd();
        if ($perConversation > 0 && $spent >= $perConversation) {
            throw new BudgetExceededException(sprintf(
                'Esta conversación alcanzó su tope de US$ %.2f (llevas US$ %.2f). Empieza una conversación nueva.',
                $perConversation, $spent
            ));
        }
    }
}
