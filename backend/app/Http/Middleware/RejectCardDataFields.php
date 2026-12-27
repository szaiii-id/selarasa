<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PCI DSS SAQ-A boundary: reject raw cardholder data before it reaches the
 * controller, token lookup, validation logs, or persistence.
 */
final class RejectCardDataFields
{
    /**
     * Field names that indicate raw cardholder data. Compared
     * case-insensitively with hyphens/spaces normalised to underscores.
     */
    private const FORBIDDEN_FIELDS = [
        'pan',
        'card_number',
        'cardnumber',
        'cvv',
        'cvv2',
        'cvc',
        'security_code',
        'expiry',
        'expiry_date',
        'expiry_month',
        'expiry_year',
        'exp_month',
        'exp_year',
        'card_exp',
        'track_data',
        'pin_block',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->containsCardData($request)) {
            return response()->json([
                'code' => 'raw_card_data_forbidden',
                'message' => 'Data kartu tidak boleh dikirim ke server.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $next($request);
    }

    private function containsCardData(Request $request): bool
    {
        $query = $request->query();

        if ($this->containsForbiddenKey($query)) {
            return true;
        }

        $content = trim($request->getContent());

        if ($content !== '') {
            try {
                $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = null;
            }

            if (is_array($decoded) && $this->containsForbiddenKey($decoded)) {
                return true;
            }
        }

        if (! $request->isJson()) {
            $form = $request->request->all();

            if ($this->containsForbiddenKey($form)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string|int, mixed>  $payload
     */
    private function containsForbiddenKey(array $payload): bool
    {
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $normalized = strtolower(str_replace(['-', ' '], '_', trim($key)));

                if (in_array($normalized, self::FORBIDDEN_FIELDS, true)) {
                    return true;
                }
            }

            if (is_array($value) && $this->containsForbiddenKey($value)) {
                return true;
            }
        }

        return false;
    }
}
