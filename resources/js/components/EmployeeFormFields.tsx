import { DocumentPinFields, PIN_RULES_HINT } from '@/components/trackngo/DocumentPinFields';
import { EMAIL_HINT, MOBILE_HINT, MOBILE_LENGTH, documentPinError, emailError, mobileDigits, mobileNumberError, nameError } from '@/lib/form-rules';

export type EmployeeFieldValues = {
    first_name: string;
    middle_name: string;
    last_name: string;
    email: string;
    department_id: string | number;
    role_id: string | number;
    mobile_number: string;
    password: string;
    document_pin: string;
    document_pin_confirmation: string;
};

type Props = {
    data: EmployeeFieldValues;
    setData: (field: keyof EmployeeFieldValues, value: string) => void;
    errors: Partial<Record<string, string>>;
    departments: any[];
    roles: any[];
    passwordPlaceholder: string;
    /**
     * Document PIN (asked before downloads): 'register' sets it with the new account (required for every role
     * that handles documents), 'reset' replaces a forgotten one, 'hidden' when HR edits their own record
     */
    pinMode: 'register' | 'reset' | 'hidden';
    /** 'reset' mode: whether the employee already has a PIN */
    hasPin?: boolean;
};

/** Roles that only monitor documents (CART) need no document PIN; mirrors config/document_permissions.php */
// Mirrors config/document_permissions.php pin_exempt_roles (roles that never handle documents)
const PIN_EXEMPT_ROLES = ['CART', 'Data Protection Officer', 'Security Analyst'];

export function roleNeedsPin(roles: any[], roleId: string | number): boolean {
    const role = roles.find(r => String(r.role_id) === String(roleId));

    return !role || !PIN_EXEMPT_ROLES.includes(role.role_name);
}

type PinMode = Props['pinMode'];

/** Whether the PIN fields are on screen (a PIN typed before switching to an exempt role must not be posted) */
export function pinFieldsShown(pinMode: PinMode, roles: any[], roleId: string | number): boolean {
    return pinMode === 'reset' || (pinMode === 'register' && roleNeedsPin(roles, roleId));
}

/**
 * Client-side mirror of the HR account rules (EmployeeController), keyed like the server errors, so a single
 * click either saves or marks exactly the fields to fix.
 */
export function validateEmployee(
    data: EmployeeFieldValues,
    { roles, pinMode, passwordRequired }: { roles: any[]; pinMode: PinMode; passwordRequired: boolean },
): Record<string, string> {
    const password = data.password;
    const found: Record<string, string | null> = {
        first_name: nameError(data.first_name, 'first name', true),
        middle_name: nameError(data.middle_name, 'middle name', false),
        last_name: nameError(data.last_name, 'last name', true),
        email: emailError(data.email),
        department_id: data.department_id ? null : 'Select the department.',
        role_id: data.role_id ? null : 'Select the system role.',
        mobile_number: mobileNumberError(data.mobile_number),
        password: !password
            ? (passwordRequired ? 'Set a login password (at least 8 characters).' : null)
            : (password.length < 8 ? 'The password must be at least 8 characters.' : null),
        document_pin: pinFieldsShown(pinMode, roles, data.role_id)
            ? documentPinError(data.document_pin, data.document_pin_confirmation, pinMode === 'register')
            : null,
    };

    return Object.fromEntries(Object.entries(found).filter(([, message]) => message)) as Record<string, string>;
}

/** Name, contact, department / role, password and document PIN fields of the HR Add and Edit Employee pages. */
export function EmployeeFormFields({ data, setData, errors, departments, roles, passwordPlaceholder, pinMode, hasPin = false }: Props) {
    const pinRequired = pinMode === 'register' && roleNeedsPin(roles, data.role_id);

    return (
        <>
            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="space-y-4 md:col-span-2">
                    <label className="text-sm font-medium text-[var(--tng-slate-700)]">Employee Name</label>
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div className="space-y-1">
                            <input
                                type="text"
                                maxLength={60}
                                value={data.first_name}
                                onChange={e => setData('first_name', e.target.value)}
                                className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.first_name ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                                placeholder="First Name (e.g. Juan)"
                            />
                            {errors.first_name && <p className="text-xs text-red-500">{errors.first_name}</p>}
                        </div>
                        <div className="space-y-1">
                            <input
                                type="text"
                                maxLength={60}
                                value={data.middle_name}
                                onChange={e => setData('middle_name', e.target.value)}
                                className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.middle_name ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                                placeholder="Middle Name (Optional)"
                            />
                            {errors.middle_name && <p className="text-xs text-red-500">{errors.middle_name}</p>}
                        </div>
                        <div className="space-y-1">
                            <input
                                type="text"
                                maxLength={60}
                                value={data.last_name}
                                onChange={e => setData('last_name', e.target.value)}
                                className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.last_name ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                                placeholder="Last Name (e.g. Dela Cruz)"
                            />
                            {errors.last_name && <p className="text-xs text-red-500">{errors.last_name}</p>}
                        </div>
                    </div>
                </div>
                <div className="space-y-2">
                    <label className="text-sm font-medium text-[var(--tng-slate-700)]">Email Address</label>
                    <input
                        type="email"
                        maxLength={100}
                        value={data.email}
                        onChange={e => setData('email', e.target.value)}
                        className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.email ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                        placeholder="juan@mati.gov.ph"
                    />
                    {errors.email
                        ? <p className="text-xs text-red-500">{errors.email}</p>
                        : <p className="text-xs text-[var(--tng-slate-400)]">{EMAIL_HINT}</p>}
                </div>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="space-y-2">
                    <label className="text-sm font-medium text-[var(--tng-slate-700)]">Department</label>
                    <select
                        value={data.department_id}
                        onChange={e => setData('department_id', e.target.value)}
                        className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.department_id ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                    >
                        <option value="">Select Department</option>
                        {departments.map(dept => (
                            <option key={dept.department_id} value={dept.department_id}>{dept.department_name}</option>
                        ))}
                    </select>
                    {errors.department_id && <p className="text-xs text-red-500">{errors.department_id}</p>}
                </div>
                <div className="space-y-2">
                    <label className="text-sm font-medium text-[var(--tng-slate-700)]">System Role</label>
                    <select
                        value={data.role_id}
                        onChange={e => setData('role_id', e.target.value)}
                        className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.role_id ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                    >
                        <option value="">Select Role</option>
                        {roles.map(role => (
                            <option key={role.role_id} value={role.role_id}>{role.role_name}</option>
                        ))}
                    </select>
                    {errors.role_id && <p className="text-xs text-red-500">{errors.role_id}</p>}
                </div>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="space-y-2">
                    <label className="text-sm font-medium text-[var(--tng-slate-700)]">Mobile Number</label>
                    <input
                        type="text"
                        inputMode="numeric"
                        maxLength={MOBILE_LENGTH}
                        value={data.mobile_number}
                        onChange={e => setData('mobile_number', mobileDigits(e.target.value))}
                        className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.mobile_number ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                        placeholder="09171234567"
                    />
                    {errors.mobile_number
                        ? <p className="text-xs text-red-500">{errors.mobile_number}</p>
                        : <p className="text-xs text-[var(--tng-slate-400)]">{MOBILE_HINT}</p>}
                </div>
                <div className="space-y-2">
                    <label className="text-sm font-medium text-[var(--tng-slate-700)]">Password</label>
                    <input
                        type="password"
                        value={data.password}
                        onChange={e => setData('password', e.target.value)}
                        className={`w-full rounded-xl border px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.password ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                        placeholder={passwordPlaceholder}
                    />
                    {errors.password && <p className="text-xs text-red-500">{errors.password}</p>}
                </div>
            </div>

            {pinFieldsShown(pinMode, roles, data.role_id) && (
                <div className="space-y-3 rounded-xl border border-[var(--tng-slate-200)] bg-[var(--tng-slate-50)] p-4">
                    <div>
                        <p className="text-sm font-medium text-[var(--tng-slate-800)]">
                            {pinMode === 'register' ? 'Document PIN' : 'Reset Document PIN'}
                        </p>
                        <p className="text-xs text-[var(--tng-slate-500)]">
                            {pinMode === 'register'
                                ? 'Required for accounts that handle documents: it is asked before any document is downloaded or exported. Give it to the employee privately; they can change it in Profile Settings.'
                                : `${hasPin ? 'This employee has a document PIN.' : 'This employee has no document PIN yet, so they cannot download documents.'} Leave blank to keep it; fill in to reset a forgotten PIN.`}
                        </p>
                    </div>
                    <DocumentPinFields
                        label={pinMode === 'register' ? 'Document PIN' : 'New Document PIN'}
                        pin={data.document_pin}
                        confirmation={data.document_pin_confirmation}
                        onPinChange={v => setData('document_pin', v)}
                        onConfirmationChange={v => setData('document_pin_confirmation', v)}
                        required={pinRequired}
                        hint={PIN_RULES_HINT}
                        error={errors.document_pin}
                        inputClassName={`w-full rounded-xl border bg-white px-4 py-3 text-sm focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 ${errors.document_pin ? 'border-red-500' : 'border-[var(--tng-slate-200)]'}`}
                        labelClassName="block text-sm font-medium text-[var(--tng-slate-700)]"
                    />
                </div>
            )}
        </>
    );
}
