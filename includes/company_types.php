<?php
/**
 * The company types CORA can be used for.
 *
 * One list, used by the onboarding form (the dropdown), by the portfolio cards
 * and by the companies table, so the wording can never disagree between them.
 * The key is what goes into ORGANIZATION.Organization_Type; the label is what a
 * person reads. Adding a vertical means one line here — nothing else changes,
 * because the column is a plain varchar.
 */

/**
 * @return array<string, array{label: string, note: string}>
 */
function coraCompanyTypes(): array
{
    return [
        'microfinance' => [
            'label' => 'Microfinance',
            'note'  => 'Loans, instalments and field collection',
        ],
        'sacco' => [
            'label' => 'SACCO',
            'note'  => 'Savings and credit co-operative',
        ],
        'bank' => [
            'label' => 'Bank',
            'note'  => 'Credit institution recovering retail loans',
        ],
        'real_estate' => [
            'label' => 'Real estate',
            'note'  => 'Rent arrears and property management',
        ],
        'retail' => [
            'label' => 'Retail',
            'note'  => 'Credit sales, hire purchase and shop accounts',
        ],
        'utilities' => [
            'label' => 'Utilities',
            'note'  => 'Water, power and waste bills',
        ],
        'telecom' => [
            'label' => 'Telecom',
            'note'  => 'Subscriptions and device financing',
        ],
        'healthcare' => [
            'label' => 'Healthcare',
            'note'  => 'Patient and insurance balances',
        ],
        'education' => [
            'label' => 'Education',
            'note'  => 'School fees and bursary follow-up',
        ],
        'agriculture' => [
            'label' => 'Agriculture',
            'note'  => 'Input credit and out-grower schemes',
        ],
        'logistics' => [
            'label' => 'Logistics',
            'note'  => 'Haulage, fuel and fleet credit',
        ],
        'insurance' => [
            'label' => 'Insurance',
            'note'  => 'Premium collection and renewals',
        ],
        'other' => [
            'label' => 'Other',
            'note'  => 'Any other receivables business',
        ],
    ];
}

/** The type used when none is chosen. */
const CORA_DEFAULT_COMPANY_TYPE = 'microfinance';

/**
 * Is this one of the types we offer?
 */
function coraCompanyTypeIsValid(?string $key): bool
{
    return $key !== null && isset(coraCompanyTypes()[$key]);
}

/**
 * The label for a stored type. Unknown values (rows created before this list
 * existed, or edited by hand) still render as something readable.
 */
function coraCompanyTypeLabel(?string $key): string
{
    $key = strtolower(trim((string)$key));
    if ($key === '') {
        return coraCompanyTypes()[CORA_DEFAULT_COMPANY_TYPE]['label'];
    }

    $types = coraCompanyTypes();
    if (isset($types[$key])) {
        return $types[$key]['label'];
    }

    return ucfirst(str_replace(['_', '-'], ' ', $key));
}

/**
 * <option> list for a company-type select, with the current value selected.
 */
function coraCompanyTypeOptions(?string $selected = null): string
{
    $selected = strtolower(trim((string)$selected));
    if (!coraCompanyTypeIsValid($selected)) {
        $selected = CORA_DEFAULT_COMPANY_TYPE;
    }

    $html = '';
    foreach (coraCompanyTypes() as $key => $type) {
        $html .= sprintf(
            '<option value="%s" title="%s"%s>%s</option>',
            htmlspecialchars($key),
            htmlspecialchars($type['note']),
            $key === $selected ? ' selected' : '',
            htmlspecialchars($type['label'])
        );
    }

    return $html;
}
