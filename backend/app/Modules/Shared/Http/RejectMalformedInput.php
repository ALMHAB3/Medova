<?php

namespace App\Modules\Shared\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/** PostgreSQL text cannot hold invalid UTF-8 or NUL, so such input is refused before anything reads it. */
final class RejectMalformedInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $this->check(rawurldecode($request->getPathInfo()));

        // The raw text as well: PHP silently cuts a key at its first NUL when it parses it.
        $this->check(urldecode((string) $request->server->get('QUERY_STRING')));
        if ($request->getContentTypeFormat() === 'form') {
            $this->check(urldecode($request->getContent()));
        }

        $this->check($request->query->all());
        $this->check($request->request->all());
        $this->check($request->files->all());

        if ($request->isJson() && $request->getContent() !== '') {
            $json = json_decode($request->getContent(), true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new BadRequestHttpException;
            }

            $this->check($json);
        }

        return $next($request);
    }

    private function check(mixed $value): void
    {
        if ($value instanceof UploadedFile) {
            $value = $value->getClientOriginalName();
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $this->check($key);
                $this->check($item);
            }
        } elseif (is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
            throw new BadRequestHttpException;
        }
    }
}
