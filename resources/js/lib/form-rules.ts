/**
 * Field rules shared by the account and intake forms, so a form shows exactly what is wrong before it posts.
 * They mirror the server: StoreDocumentRequest::NAME_PATTERN, App\Support\PhilippineMobile (numbers are stored
 * as 09XXXXXXXXX) and App\Rules\DocumentPin.
 */

/** Letters (incl. ñ / accented), spaces, periods, apostrophes and hyphens */
export const NAME_PATTERN = /^[\p{L}\s.'-]+$/u;
export const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
/** Under email fields: the server checks the format only (App\Support\EmailAddress), never that the mailbox exists */
export const EMAIL_HINT = 'Only the format is checked, not whether the mailbox exists';

export const MOBILE_LENGTH = 11;
export const MOBILE_HINT = '11 digits starting with 09 (Globe, TM, Smart, TNT, Sun or DITO)';

/**
 * 09xx prefixes of Globe / TM / GOMO, Smart / TNT, Sun and DITO (mirrors PhilippineMobile::NETWORK_PREFIXES; add new
 * ones in both places). A number on any other prefix cannot exist.
 */
export const NETWORK_PREFIXES = new Set([
    // Globe / TM / GOMO
    '0904', '0905', '0906', '0915', '0916', '0917', '0926', '0927', '0935', '0936', '0937', '0945', '0953', '0954',
    '0955', '0956', '0962', '0965', '0966', '0967', '0975', '0976', '0977', '0978', '0979', '0995', '0996', '0997',
    // Smart / TNT
    '0907', '0908', '0909', '0910', '0911', '0912', '0913', '0914', '0918', '0919', '0920', '0921', '0928', '0929',
    '0930', '0938', '0939', '0940', '0946', '0947', '0948', '0949', '0950', '0951', '0961', '0963', '0968', '0969',
    '0970', '0981', '0989', '0998', '0999',
    // Sun (now Smart)
    '0922', '0923', '0924', '0925', '0931', '0932', '0933', '0934', '0941', '0942', '0943', '0944', '0973', '0974',
    // DITO
    '0991', '0992', '0993', '0994',
]);

/** Keeps only digits, at most 11 (a mobile number is typed as 09XXXXXXXXX) */
export const mobileDigits = (value: string) => value.replace(/\D/g, '').slice(0, MOBILE_LENGTH);

/** Obvious filler: 09000000000, 09123456789, or the last 7 digits repeated / a straight run (09171234567, 09170000000) */
function isFillerNumber(number: string): boolean {
    const subscriber = number.slice(2);
    const line = number.slice(4);

    return new Set(subscriber).size === 1 || subscriber === '123456789'
        || new Set(line).size === 1 || '0123456789'.includes(line) || '9876543210'.includes(line);
}

/** Why a mobile number is refused (mirrors PhilippineMobile::problem), or null when it is a real 09XXXXXXXXX number */
export function mobileNumberError(value: string, label = 'mobile number'): string | null {
    const number = value.trim();

    if (!number) {
        return `The ${label} is required.`;
    }

    if (!/^\d+$/.test(number)) {
        return `Use digits only (${MOBILE_HINT}).`;
    }

    if (!number.startsWith('09')) {
        return `The ${label} must start with 09.`;
    }

    // Checked as soon as the prefix is typed, so a made-up number is caught before the rest is entered
    if (number.length >= 4 && !NETWORK_PREFIXES.has(number.slice(0, 4))) {
        return `This is not a real mobile number: ${number.slice(0, 4)} is not used by any Philippine network.`;
    }

    if (number.length !== MOBILE_LENGTH) {
        return `The ${label} must be exactly ${MOBILE_LENGTH} digits (${number.length} entered).`;
    }

    if (isFillerNumber(number)) {
        return `Enter a real ${label}, not a sample or filler number.`;
    }

    return null;
}

/**
 * Names as typed with the first letter of every word in capitals ("juan dela cruz" → "Juan Dela Cruz",
 * "maria-clara" → "Maria-Clara"); the other letters are left as typed. Mirrors StoreDocumentRequest::capitalizeName.
 */
export function capitalizeWords(value: string): string {
    return value.replace(/(^|[\s.-])(\p{Ll})/gu, (_, before: string, letter: string) => before + letter.toUpperCase());
}

/** Why a person's name is refused, or null */
export function nameError(value: string, label: string, required: boolean): string | null {
    const name = value.trim();

    if (!name) {
        return required ? `The ${label} is required.` : null;
    }

    if (!NAME_PATTERN.test(name)) {
        return `The ${label} may only contain letters, spaces, periods, apostrophes and hyphens.`;
    }

    return null;
}

/** Why an email address is refused, or null */
export function emailError(value: string, required = true): string | null {
    const email = value.trim();

    if (!email) {
        return required ? 'The email address is required.' : null;
    }

    return EMAIL_PATTERN.test(email) ? null : 'Enter a valid email address, e.g. juan@mati.gov.ph.';
}

const COMMON_PINS = ['123123', '121212', '112233', '111222', '159753', '147258', '789456', '696969', '102030', '010203'];

/** One digit repeated, a straight run up or down, or a common pattern (App\Rules\DocumentPin::isEasyToGuess) */
export function pinIsEasyToGuess(pin: string): boolean {
    const digits = pin.split('').map(Number);
    const steps = new Set(digits.slice(1).map((digit, i) => digit - digits[i]));
    const [step] = steps;

    return new Set(digits).size === 1 || (steps.size === 1 && Math.abs(step) === 1) || COMMON_PINS.includes(pin);
}

/** Why a new document PIN (and its confirmation) is refused, or null */
export function documentPinError(pin: string, confirmation: string, required: boolean): string | null {
    if (!pin) {
        return required ? 'Set a 6-digit document PIN.' : (confirmation ? 'Enter the new PIN in both boxes.' : null);
    }

    if (!/^\d{6}$/.test(pin)) {
        return 'The document PIN must be exactly 6 digits.';
    }

    if (pinIsEasyToGuess(pin)) {
        return 'This PIN is too easy to guess. Avoid repeated digits, straight sequences and common patterns.';
    }

    return pin === confirmation ? null : 'The document PIN confirmation does not match.';
}
