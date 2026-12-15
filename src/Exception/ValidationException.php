<?php

declare(strict_types=1);

namespace CoolPay\Exception;

/**
 * HTTP 422: the request was understood but refused. `validation` lists the fields in
 * getIssues(); `amount_mismatch` (items do not add up to the amount) and
 * `payment_method_unavailable` carry their own getDetails().
 */
class ValidationException extends ApiErrorException
{
    /**
     * The field issues of a `validation` error: a list of `['path' => 'items.0.qty', 'message' => '...']`
     * (`path` is dotted, empty for the whole body). Empty for other 422 errors.
     *
     * @return list<array<string, mixed>>
     */
    public function getIssues(): array
    {
        $details = $this->getDetails();
        if (!is_array($details) || !isset($details['issues']) || !is_array($details['issues'])) {
            return [];
        }

        $issues = [];
        foreach ($details['issues'] as $issue) {
            if (is_array($issue)) {
                $issues[] = $issue;
            }
        }

        return $issues;
    }
}
