<?php

declare(strict_types=1);

namespace App;

use Componenta\Http\Router\Attribute\Route;

final class Welcome
{
    /** @return array{status: string, message: string}|string */
    #[Route('welcome', '/', 'GET')]
    public function __invoke(): array|string
    {
        if (function_exists('view')) {
            return self::requireHtml(view('welcome'));
        }

        return [
            'status' => 'ok',
            'message' => 'Componenta Framework skeleton is running.',
        ];
    }

    // The global helper may be supplied by the host when Templater App is absent.
    private static function requireHtml(mixed $html): string
    {
        if (!is_string($html)) {
            throw new \UnexpectedValueException('The welcome view must return a string.');
        }

        return $html;
    }
}
