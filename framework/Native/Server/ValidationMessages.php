<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Contracts\Debug\ExceptionHandler;
use Arknox\Foundation\Exceptions\Handler;
use Arknox\Http\Request;
use Arknox\Validation\ValidationRuleParser;
use Arknox\Validation\Validator;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The 422 messages of a rule set, produced by Laravel's own validator and translator at build
 * time, so lang files, custom attribute names and pluralization match PHP exactly.
 */
final class ValidationMessages
{
    private const SILENT = ['Nullable', 'Sometimes', 'Bail'];

    /**
     * @param array<string, list<string>> $rules
     * @return array{fields: list<string>, messages: list<list<string>>, more: list<string>}|null null when the app renders validation errors its own way
     */
    public static function for(array $rules): ?array
    {
        if (! self::defaultRendering()) {
            return null;
        }

        /** @var Validator $validator */
        $validator = app('validator')->make([], $rules);
        $getMessage = new ReflectionMethod($validator, 'getMessage');

        $fields = [];
        $messages = [];
        $total = 0;
        foreach ($rules as $field => $fieldRules) {
            $fields[] = (string) $field;
            $list = [];
            foreach ($fieldRules as $rule) {
                [$name, $parameters] = ValidationRuleParser::parse($rule);
                if (in_array($name, self::SILENT, true)) {
                    $list[] = '';

                    continue;
                }
                $message = $validator->makeReplacements($getMessage->invoke($validator, (string) $field, $name), (string) $field, $name, $parameters);
                if (! is_string($message)) {
                    return null;
                }
                $list[] = $message;
                $total++;
            }
            $messages[] = $list;
        }

        $more = [];
        for ($count = 1; $count < $total; $count++) {
            $pluralized = $count === 1 ? 'error' : 'errors';
            $more[] = (string) $validator->getTranslator()->choice("(and :count more {$pluralized})", $count, ['count' => $count]);
        }

        return ['fields' => $fields, 'messages' => $messages, 'more' => $more];
    }

    public static function defaultRendering(): bool
    {
        $handler = app(ExceptionHandler::class);
        if ($handler::class !== Handler::class) {
            return false;
        }
        foreach (['renderCallbacks', 'exceptionMap', 'shouldRenderJsonWhenCallback', 'finalizeResponseCallback'] as $property) {
            if (! empty((new ReflectionProperty($handler, $property))->getValue($handler))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The production HTML of a 404, when it is the same page whatever the request and message.
     */
    public static function notFoundPage(): ?string
    {
        if (! self::defaultRendering()) {
            return null;
        }
        $app = app();
        $debug = config('app.debug');
        $previous = $app->bound('request') ? $app['request'] : null;
        config(['app.debug' => false]);
        $pages = [];
        try {
            foreach (['http://a.test/x/1', 'https://b.test:8443/y/z?q=1'] as $uri) {
                $request = Request::create($uri, 'DELETE');
                $app->instance('request', $request);
                $response = $app->make(ExceptionHandler::class)->render($request, new NotFoundHttpException("missing {$uri}"));
                if ($response->getStatusCode() !== 404 || ! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
                    return null;
                }
                $pages[] = (string) $response->getContent();
            }
        } finally {
            config(['app.debug' => $debug]);
            if ($previous !== null) {
                $app->instance('request', $previous);
            }
        }

        return $pages[0] === $pages[1] ? $pages[0] : null;
    }
}
