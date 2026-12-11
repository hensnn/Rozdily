<?php
declare(strict_types=1);

/**
 * Chyba při volání Gemini. $fatal = nemá smysl zkoušet znovu (špatný klíč, neznámý model, zablokované zadání).
 */
final class GeminiError extends RuntimeException
{
    public function __construct(string $message, public readonly bool $fatal = false)
    {
        parent::__construct($message);
    }
}
