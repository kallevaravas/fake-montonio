<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * A refused API request, answered in Montonio's shape: {"statusCode": 401, "message": "STORE_NOT_FOUND", "error":
 * "Unauthorized"}. A request with wrong fields gets the list of what is wrong as "message".
 */
final class ApiError extends \RuntimeException
{
    /** The "error" of each status */
    private const NAMES = [
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 409 => 'Conflict',
        500 => 'Internal Server Error', 501 => 'Not Implemented',
    ];

    /**
     * @param int $status the HTTP status
     * @param string|list<string> $messages one message, or the list of a request's wrong fields
     */
    public function __construct(public readonly int $status, public readonly string|array $messages)
    {
        parent::__construct(is_array($messages) ? implode('; ', $messages) : $messages);
    }

    /**
     * A request whose fields are wrong, with each problem.
     *
     * @param list<string> $problems
     * @return self
     */
    public static function invalid(array $problems): self
    {
        return new self(400, $problems);
    }

    /**
     * The error as Montonio answers it.
     *
     * @return Response
     */
    public function response(): Response
    {
        return Response::json(['statusCode' => $this->status, 'message' => $this->messages, 'error' => self::NAMES[$this->status] ?? 'Error'], $this->status);
    }
}
