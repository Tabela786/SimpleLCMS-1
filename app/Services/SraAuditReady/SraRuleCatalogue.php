<?php

namespace App\Services\SraAuditReady;

/**
 * Official SRA citations used by the Audit Ready add-on.
 *
 * Every URL is an sra.org.uk page. Rule numbers were checked against the
 * current SRA Accounts Rules (2019) and the 2019 Codes of Conduct.
 */
class SraRuleCatalogue
{
    public const ACCOUNTS_RULES_URL = 'https://www.sra.org.uk/solicitors/standards-regulations/accounts-rules/';

    public const FIRMS_CODE_URL = 'https://www.sra.org.uk/solicitors/standards-regulations/code-conduct-firms/';

    public const SOLICITORS_CODE_URL = 'https://www.sra.org.uk/solicitors/standards-regulations/code-conduct-solicitors/';

    public const MLR_GUIDANCE_URL = 'https://www.sra.org.uk/solicitors/guidance/money-laundering-terrorist-financing-transfer-funds-information-payer-regulations-2017/';

    public const RESIDUAL_GUIDANCE_URL = 'https://www.sra.org.uk/solicitors/guidance/general-granting-authority-withdraw-residual-client-balances/';

    public const HONEST_NOTE = 'This report is prepared to support the firm\'s compliance with the SRA Accounts Rules 2019 and the SRA Code of Conduct 2019, and to assist a Reporting Accountant\'s review. Software alone does not guarantee SRA compliance. The firm remains responsible for meeting its regulatory obligations.';

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function reconciliation(): array
    {
        return [
            'citation' => 'SRA Accounts Rules 2019, rule 8.3',
            'url' => self::ACCOUNTS_RULES_URL,
            'extra_url' => null,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function residualBalances(): array
    {
        return [
            'citation' => 'SRA Accounts Rules 2019, rule 2.5',
            'url' => self::ACCOUNTS_RULES_URL,
            'extra_url' => self::RESIDUAL_GUIDANCE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function overdrawnLedgers(): array
    {
        return [
            'citation' => 'SRA Accounts Rules 2019, rule 5.3',
            'url' => self::ACCOUNTS_RULES_URL,
            'extra_url' => null,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function conflicts(): array
    {
        return [
            'citation' => 'SRA Code of Conduct for Firms 2019, paragraphs 6.1–6.2; SRA Code of Conduct for Solicitors, RELs and RFLs 2019, paragraphs 6.1–6.2',
            'url' => self::FIRMS_CODE_URL,
            'extra_url' => self::SOLICITORS_CODE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function aml(): array
    {
        return [
            'citation' => 'Money Laundering, Terrorist Financing and Transfer of Funds (Information on the Payer) Regulations 2017; SRA Code of Conduct for Firms 2019, paragraph 2.1',
            'url' => self::MLR_GUIDANCE_URL,
            'extra_url' => self::FIRMS_CODE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function clientCare(): array
    {
        return [
            'citation' => 'SRA Code of Conduct for Solicitors, RELs and RFLs 2019, paragraphs 8.6–8.7; SRA Code of Conduct for Firms 2019, paragraph 7.1',
            'url' => self::SOLICITORS_CODE_URL,
            'extra_url' => self::FIRMS_CODE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function clientUpdates(): array
    {
        return [
            'citation' => 'SRA Code of Conduct for Solicitors, RELs and RFLs 2019, paragraph 8.6; SRA Code of Conduct for Firms 2019, paragraph 7.1. The day threshold is firm practice, not an SRA day-count.',
            'url' => self::SOLICITORS_CODE_URL,
            'extra_url' => self::FIRMS_CODE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function authority(): array
    {
        return [
            'citation' => 'SRA Code of Conduct for Solicitors, RELs and RFLs 2019, paragraph 4.1; SRA Code of Conduct for Firms 2019, paragraph 7.1 (client information at paragraphs 8.6–8.7)',
            'url' => self::SOLICITORS_CODE_URL,
            'extra_url' => self::FIRMS_CODE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function fileReviews(): array
    {
        return [
            'citation' => 'SRA Code of Conduct for Firms 2019, paragraph 4.4',
            'url' => self::FIRMS_CODE_URL,
            'extra_url' => null,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function breaches(): array
    {
        return [
            'citation' => 'SRA Accounts Rules 2019, rule 6.1; SRA Code of Conduct for Firms 2019, paragraph 3.9',
            'url' => self::ACCOUNTS_RULES_URL,
            'extra_url' => self::FIRMS_CODE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function complaints(): array
    {
        return [
            'citation' => 'SRA Code of Conduct for Solicitors, RELs and RFLs 2019, paragraphs 8.2–8.5; SRA Code of Conduct for Firms 2019, paragraph 7.1',
            'url' => self::SOLICITORS_CODE_URL,
            'extra_url' => self::FIRMS_CODE_URL,
        ];
    }

    /**
     * @return array{citation: string, url: string, extra_url: string|null}
     */
    public static function undertakings(): array
    {
        return [
            'citation' => 'SRA Code of Conduct for Firms 2019, paragraph 1.3; SRA Code of Conduct for Solicitors, RELs and RFLs 2019, paragraph 1.3',
            'url' => self::FIRMS_CODE_URL,
            'extra_url' => self::SOLICITORS_CODE_URL,
        ];
    }
}
