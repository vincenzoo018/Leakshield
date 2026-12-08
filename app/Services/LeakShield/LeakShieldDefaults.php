<?php

namespace App\Services\LeakShield;

use App\Models\LeakShield\Detector;
use App\Models\LeakShield\Policy;
use App\Models\Role;
use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Support\Facades\DB;

/**
 * LeakShield's starting configuration: the two LeakShield roles, the Detection Rules (one per entity type the engine
 * knows) and the default policies, approved as system defaults. install() only adds what is missing, so it never
 * overwrites a threshold or context word the DPO has changed.
 */
class LeakShieldDefaults
{
    public const ROLES = [
        'Data Protection Officer' => 'Data Protection Officer',
        'Security Analyst'        => 'IT Security Analyst',
    ];

    /** Personal identifiers that make a file "personal records" (names and places alone do not) */
    public const IDENTIFIERS = [
        'EMAIL_ADDRESS', 'PH_MOBILE', 'BIRTH_DATE', 'STUDENT_ID', 'PH_TIN', 'PH_SSS', 'PH_PHILHEALTH', 'PH_PAGIBIG', 'PH_PHILSYS',
    ];

    public const GOVERNMENT_IDS = ['PH_TIN', 'PH_SSS', 'PH_PHILHEALTH', 'PH_PAGIBIG', 'PH_PHILSYS'];

    public const SECRETS = ['PRIVATE_KEY_BLOCK', 'PASSWORD_ASSIGNMENT', 'AWS_ACCESS_KEY'];

    /** entity => [label, category, method, min score, context words (null = no context), enabled, description] */
    public const DETECTORS = [
        'PERSON'              => ['Person name', 'personal', 'ner', 0.6, null, true, 'Names in running text and tables, found by spaCy named-entity recognition through Presidio.'],
        'LOCATION'            => ['Location / address', 'personal', 'ner', 0.6, null, true, 'Places and addresses found by spaCy named-entity recognition.'],
        'DATE_TIME'           => ['Date or time', 'personal', 'ner', 0.6, null, true, 'Dates and times found by spaCy. Not personal by itself; see Birth date.'],
        'BIRTH_DATE'          => ['Birth date', 'personal', 'pattern', 0.5, ['birth', 'birthday', 'dob', 'born', 'bday'], true, 'A date with a birth-related word just before it (context-aware scoring).'],
        'EMAIL_ADDRESS'       => ['Email address', 'contact', 'pattern', 0.5, ['email', 'mail', 'contact'], true, 'Email addresses (Presidio built-in recognizer).'],
        'PH_MOBILE'           => ['Philippine mobile number', 'contact', 'pattern', 0.5, ['mobile', 'cell', 'contact', 'phone', 'tel', 'sms', 'viber'], true, '09XX / +639XX mobile numbers.'],
        'PHONE_NUMBER'        => ['Phone number (landline)', 'contact', 'pattern', 0.5, ['phone', 'tel', 'telephone', 'landline', 'contact', 'fax'], true, 'Philippine landline numbers such as (087) 388-1234, validated with Google\'s phonenumbers library.'],
        'PH_TIN'              => ['TIN (BIR)', 'identifier', 'pattern', 0.5, ['tin', 'tax', 'taxpayer', 'bir'], true, 'Tax Identification Number, 123-456-789 or with a branch code. A bare 9-digit number needs a context word.'],
        'PH_SSS'              => ['SSS number', 'identifier', 'pattern', 0.5, ['sss', 'social', 'security'], true, 'Social Security System number, 12-3456789-0.'],
        'PH_PHILHEALTH'       => ['PhilHealth number', 'identifier', 'pattern', 0.5, ['philhealth', 'phic', 'health', 'insurance'], true, 'PhilHealth Identification Number, 12-345678901-2.'],
        'PH_PAGIBIG'          => ['Pag-IBIG MID number', 'identifier', 'pattern', 0.5, ['ibig', 'pagibig', 'hdmf', 'mid'], true, 'Pag-IBIG Membership ID, 1234-5678-9012 (needs a context word).'],
        'PH_PHILSYS'          => ['PhilSys number (PSN)', 'identifier', 'pattern', 0.5, ['philsys', 'psn', 'national', 'philid', 'pcn'], true, 'National ID (PhilSys) number, 1234-5678-9012-3456 (needs a context word).'],
        'STUDENT_ID'          => ['Student ID number', 'identifier', 'pattern', 0.5, ['student', 'scholar', 'learner', 'enrollee'], true, 'Year-sequence student numbers (2023-00123), e.g. scholarship lists; needs a context word.'],
        'CREDIT_CARD'         => ['Credit / debit card number', 'financial', 'checksum', 0.5, ['credit', 'card', 'visa', 'mastercard', 'payroll'], true, 'Card numbers, validated with the Luhn checksum before they are flagged.'],
        'BANK_ACCOUNT'        => ['Bank account number', 'financial', 'pattern', 0.5, ['account', 'acct', 'bank', 'savings', 'deposit', 'atm'], true, 'Bank account numbers (10-16 digits); reported only with a word such as "Account No." just before them.'],
        'PRIVATE_KEY_BLOCK'   => ['Private key', 'secret', 'pattern', 0.5, null, true, 'PEM private key blocks (deploy keys, certificates).'],
        'PASSWORD_ASSIGNMENT' => ['Password in plain text', 'secret', 'pattern', 0.5, null, true, '"password = ..." style assignments in notes and configuration files.'],
        'AWS_ACCESS_KEY'      => ['Cloud access key', 'secret', 'pattern', 0.5, ['aws', 'access', 'key'], true, 'AWS access key IDs (AKIA..., ASIA...).'],
        'IP_ADDRESS'          => ['IP address', 'technical', 'pattern', 0.6, ['ip', 'address', 'server', 'host'], false, 'IPv4 / IPv6 addresses (off by default: rarely personal data on its own).'],
    ];

    public const FINANCIAL = ['CREDIT_CARD', 'BANK_ACCOUNT'];

    public const CONTACT = ['EMAIL_ADDRESS', 'PH_MOBILE', 'PHONE_NUMBER'];

    /** name => [description, match type, data types, threshold, severity, folder kinds] */
    public const POLICIES = [
        ['Bulk personal records', 'A file holding many people\'s identifiers, such as a masterlist or an export.', 'record_count', self::IDENTIFIERS, 10, 'high', null],
        ['Government ID exposure', 'TIN, SSS, PhilHealth, Pag-IBIG or PhilSys numbers.', 'entity_count', self::GOVERNMENT_IDS, 1, 'medium', null],
        ['Financial data exposure', 'Card numbers that pass the Luhn checksum, and bank account numbers.', 'entity_count', self::FINANCIAL, 1, 'high', null],
        ['Contact details exposure', 'Several email addresses or phone numbers in one file.', 'entity_count', self::CONTACT, 3, 'low', null],
        ['Credential or secret leak', 'Private keys, plain-text passwords or cloud access keys.', 'entity_count', self::SECRETS, 1, 'high', null],
        ['Personal data in a shared or outgoing folder', 'Exfiltration indicator: personal data placed where it can leave the office.', 'entity_count', [...self::IDENTIFIERS, ...self::FINANCIAL], 1, 'high', ['shared', 'outgoing']],
        ['Renamed copy of a sensitive file', 'Exfiltration indicator: the same file (SHA-256) found again under another name or folder.', 'renamed_copy', [...self::IDENTIFIERS, ...self::FINANCIAL, ...self::SECRETS], 1, 'medium', null],
    ];

    /**
     * Data types added after the first release join the system-default policies that nobody has changed (never
     * approved by a person); a policy the DPO edited or approved is left exactly as it is.
     */
    public static function extendSystemPolicies(): void
    {
        foreach (self::POLICIES as [$name, , $type, $entities]) {
            $policy = Policy::where('name', $name)->where('match_type', $type)->whereNull('approved_by')->where('approval_status', 'approved')->first();
            if (!$policy) {
                continue;
            }
            $missing = array_values(array_diff($entities, (array) $policy->entity_types));
            if ($missing) {
                $policy->update(['entity_types' => array_values(array_unique([...(array) $policy->entity_types, ...$missing]))]);
            }
        }
    }

    public static function install(): void
    {
        $now = now();

        foreach (self::ROLES as $name => $position) {
            if (!Role::where('role_name', $name)->exists()) {
                Role::create(['role_name' => $name, 'position' => $position]);
            }
        }

        foreach (self::DETECTORS as $entity => [$label, $category, $method, $minScore, $context, $enabled, $description]) {
            if (Detector::where('entity_type', $entity)->exists()) {
                continue;
            }
            Detector::create([
                'entity_type'      => $entity,
                'label'            => $label,
                'category'         => $category,
                'method'           => $method,
                'description'      => $description,
                'min_score'        => $minScore,
                'context_words'    => $context,
                'supports_context' => $context !== null,
                'is_enabled'       => $enabled,
            ]);
        }

        if (Policy::query()->exists()) {
            return;
        }

        DB::connection(LeakShieldDb::connection())->transaction(function () use ($now) {
            foreach (self::POLICIES as [$name, $description, $type, $entities, $threshold, $severity, $kinds]) {
                Policy::create([
                    'name'            => $name,
                    'description'     => $description,
                    'match_type'      => $type,
                    'entity_types'    => $entities,
                    'threshold'       => $threshold,
                    'severity'        => $severity,
                    'folder_kinds'    => $kinds,
                    'is_enabled'      => true,
                    // System defaults start approved; any change by the DPO needs approval again
                    'approval_status' => 'approved',
                    'approved_at'     => $now,
                ]);
            }
        });
    }
}
