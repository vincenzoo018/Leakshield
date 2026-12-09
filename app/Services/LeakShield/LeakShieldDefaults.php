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
    public const IDENTIFIERS = ['EMAIL_ADDRESS', 'PH_MOBILE', 'BIRTH_DATE', 'STUDENT_ID', 'PH_TIN', 'PH_SSS', 'PH_PHILHEALTH'];

    public const GOVERNMENT_IDS = ['PH_TIN', 'PH_SSS', 'PH_PHILHEALTH'];

    /**
     * The data types of the project paper: names, locations and dates (spaCy NER); email addresses, mobile numbers,
     * TIN, SSS, PhilHealth and student ID numbers (patterns with context words); credit card numbers (Luhn check).
     *
     * entity => [label, category, method, min score, context words (null = no context), enabled, description]
     */
    public const DETECTORS = [
        'PERSON'        => ['Person name', 'personal', 'ner', 0.6, null, true, 'Names in running text and tables, found by spaCy named-entity recognition through Presidio.'],
        'LOCATION'      => ['Location / address', 'personal', 'ner', 0.6, null, true, 'Places and addresses found by spaCy named-entity recognition.'],
        'DATE_TIME'     => ['Date or time', 'personal', 'ner', 0.6, null, true, 'Dates and times found by spaCy. Not personal by itself; see Birth date.'],
        'BIRTH_DATE'    => ['Birth date', 'personal', 'pattern', 0.5, ['birth', 'birthday', 'dob', 'born', 'bday'], true, 'A date with a birth-related word just before it (context-aware scoring).'],
        'EMAIL_ADDRESS' => ['Email address', 'contact', 'pattern', 0.5, ['email', 'mail', 'contact'], true, 'Email addresses (Presidio built-in recognizer).'],
        'PH_MOBILE'     => ['Philippine mobile number', 'contact', 'pattern', 0.5, ['mobile', 'cell', 'contact', 'phone', 'tel', 'sms', 'viber'], true, '09XX / +639XX mobile numbers.'],
        'PH_TIN'        => ['TIN (BIR)', 'identifier', 'pattern', 0.5, ['tin', 'tax', 'taxpayer', 'bir'], true, 'Tax Identification Number, 123-456-789 or with a branch code. A bare 9-digit number needs a context word.'],
        'PH_SSS'        => ['SSS number', 'identifier', 'pattern', 0.5, ['sss', 'social', 'security'], true, 'Social Security System number, 12-3456789-0.'],
        'PH_PHILHEALTH' => ['PhilHealth number', 'identifier', 'pattern', 0.5, ['philhealth', 'phic', 'health', 'insurance'], true, 'PhilHealth Identification Number, 12-345678901-2.'],
        'STUDENT_ID'    => ['Student ID number', 'identifier', 'pattern', 0.5, ['student', 'scholar', 'learner', 'enrollee'], true, 'Year-sequence student numbers (2023-00123), e.g. scholarship lists; needs a context word.'],
        'CREDIT_CARD'   => ['Credit / debit card number', 'financial', 'checksum', 0.5, ['credit', 'card', 'visa', 'mastercard', 'payroll', 'account'], true, 'Card numbers, validated with the Luhn checksum before they are flagged.'],
    ];

    /** name => [description, match type, data types, threshold, severity, folder kinds] */
    public const POLICIES = [
        ['Bulk personal records', 'A file holding many people\'s identifiers, such as a masterlist or an export.', 'record_count', self::IDENTIFIERS, 10, 'high', null],
        ['Government ID exposure', 'TIN, SSS or PhilHealth numbers.', 'entity_count', self::GOVERNMENT_IDS, 1, 'medium', null],
        ['Financial data exposure', 'Card numbers that pass the Luhn checksum.', 'entity_count', ['CREDIT_CARD'], 1, 'high', null],
        ['Contact details exposure', 'Several email addresses or mobile numbers in one file.', 'entity_count', ['EMAIL_ADDRESS', 'PH_MOBILE'], 3, 'low', null],
        ['Personal data in a shared or outgoing folder', 'Exfiltration indicator: personal data placed where it can leave the office.', 'entity_count', [...self::IDENTIFIERS, 'CREDIT_CARD'], 1, 'high', ['shared', 'outgoing']],
        ['Renamed copy of a sensitive file', 'Exfiltration indicator: the same file (SHA-256) found again under another name or folder.', 'renamed_copy', [...self::IDENTIFIERS, 'CREDIT_CARD'], 1, 'medium', null],
    ];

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
