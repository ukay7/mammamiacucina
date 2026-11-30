<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\EmailTemplate;
use App\Support\BusinessTime;

class CustomerStatementEmails
{
    public function __construct(private CustomerEmails $emails) {}

    public function recipient(Customer $customer): ?string
    {
        $email = strtolower(trim((string) $customer->email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public function message(array $statement): array
    {
        return EmailTemplate::renderMessage('customer_statement', $this->values($statement));
    }

    public function queue(array $statement, string $batch): void
    {
        $customer = $statement['customer'];
        $recipient = $this->recipient($customer);
        if ($recipient === null) {
            return;
        }

        $values = $this->values($statement);
        $statement['customer'] = $customer->only(['id', 'name', 'business_name', 'email']);
        $statement['customer']['email'] = $recipient;

        $this->emails->queue('customer-statement:'.$batch.':'.$customer->id, 'customer_statement',
            $recipient, $values, ['statement' => $statement], $customer);
    }

    private function values(array $statement): array
    {
        $customer = $statement['customer'];

        return [
            'name' => trim((string) $customer->name) ?: (trim((string) $customer->business_name) ?: 'there'),
            'statement_date' => BusinessTime::format($statement['doc']['date'], 'F j, Y'),
            'site_name' => $statement['doc']['brand']['name'],
        ];
    }
}
