<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Enums;

/** Why a question about a page has no answer. The screen that asked says it in its own words. */
enum PageQuestionProblem: string
{
    case NotConnected = 'not_connected';
    case NoMonthlyLimit = 'no_monthly_limit';
    case KeyRefused = 'key_refused';
    case Empty = 'empty';
    case QuestionTooLong = 'question_too_long';
    case ConversationTooLong = 'conversation_too_long';
    case PageTooLong = 'page_too_long';
    case LimitReached = 'limit_reached';
    case TooMany = 'too_many';
    case AlreadyAsking = 'already_asking';
    case ServiceRefused = 'service_refused';
    case NoAnswer = 'no_answer';
}
