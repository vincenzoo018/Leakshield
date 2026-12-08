// ── User Roles ──────────────────────────────────────────────────────
// dpo / analyst: LeakShield (Data Leak Prevention Monitor) roles
export type UserRole = 'admin' | 'mayor' | 'department_head' | 'receiving' | 'cart' | 'hr' | 'dpo' | 'analyst' | 'client';

export const ROLE_LABELS: Record<UserRole, string> = {
    admin: 'System Administrator',
    mayor: 'City Mayor',
    department_head: 'Department Head',
    receiving: 'Receiving Office',
    cart: 'CART Personnel',
    hr: 'Human Resources',
    dpo: 'Data Protection Officer',
    analyst: 'Security Analyst',
    client: 'Client',
};

// ── Department ──────────────────────────────────────────────────────
export type Department = {
    id: number;
    name: string;
    code: string;
    description?: string;
    head_id?: number;
    is_active: boolean;
};

// ── Document Type ───────────────────────────────────────────────────
export type DocumentType = {
    id: number;
    name: string;
    description?: string;
    arta_processing_days: 3 | 7 | 20;
    is_active: boolean;
};

// ── Document Status (FSM States) ────────────────────────────────────
export type DocumentStatus =
    | 'pending_registration'
    | 'submitted'
    | 'registered'
    | 'accepted'
    | 'reviewed'
    | 'approved'
    | 'for_release'
    | 'released'
    | 'returned'
    | 'rejected'
    | 'escalated'
    | 'completed'
    | 'archived';

export const STATUS_LABELS: Record<DocumentStatus, string> = {
    pending_registration: 'Pending Registration',
    submitted: 'Submitted',
    registered: 'Registered',
    accepted: 'Accepted',
    reviewed: 'Reviewed',
    approved: 'Approved',
    for_release: 'For Release',
    released: 'Released',
    returned: 'Returned',
    rejected: 'Rejected',
    escalated: 'Escalated',
    completed: 'Completed',
    archived: 'Archived',
};

export type FsmProcessType = 'external' | 'internal_dept' | 'internal_mayor';

export type FsmStepDefinition = {
    step: number;
    label: string;
    role: string;
    description?: string;
};

export const EXTERNAL_7_STEPS: FsmStepDefinition[] = [
    { step: 1, label: 'Submitted', role: 'Receiving Clerk' },
    { step: 2, label: 'Accepted', role: 'Department Head' },
    { step: 3, label: 'Reviewed', role: 'Department Head' },
    { step: 4, label: 'Forwarded', role: 'Department Head → Mayor' },
    { step: 5, label: 'Accepted', role: 'Mayor' },
    { step: 6, label: 'Reviewed', role: 'Mayor' },
    { step: 7, label: 'Released', role: 'Forwarded to Receiving Clerk → Released' },
];

export const INTERNAL_DEPT_6_STEPS: FsmStepDefinition[] = [
    { step: 1, label: 'Submitted', role: 'Department Head' },
    { step: 2, label: 'Registered', role: 'Receiving Clerk' },
    { step: 3, label: 'Reviewed', role: 'Department Head' },
    { step: 4, label: 'Forwarded', role: 'Department Head → Mayor' },
    { step: 5, label: 'Accepted', role: 'Mayor' },
    // Internal documents complete on the Mayor's final approval and go straight back to the sender
    { step: 6, label: 'Completed', role: 'Reviewed & approved by Mayor → returned to sender' },
];

export const INTERNAL_MAYOR_6_STEPS: FsmStepDefinition[] = [
    { step: 1, label: 'Submitted', role: 'Mayor' },
    { step: 2, label: 'Registered', role: 'Receiving Clerk' },
    { step: 3, label: 'Reviewed', role: 'Department Head' },
    { step: 4, label: 'Forwarded', role: 'Department Head → (next stage)' },
    { step: 5, label: 'Accepted', role: 'Department Head' },
    { step: 6, label: 'Completed', role: 'Reviewed & approved by Department → returned to sender' },
];

export const WORKFLOW_STEPS: { key: DocumentStatus; label: string }[] = [
    { key: 'submitted', label: 'Submitted' },
    { key: 'registered', label: 'Registered' },
    { key: 'accepted', label: 'Accepted' },
    { key: 'reviewed', label: 'Reviewed' },
    { key: 'approved', label: 'Approved' },
    { key: 'for_release', label: 'For Release' },
];

// ── Classification ──────────────────────────────────────────────────
export type DocumentClassification = 'normal' | 'urgent';

// ── Document ────────────────────────────────────────────────────────
export type Document = {
    id: number;
    reference_number: string; // TNG-YYYY-NNNN
    tracking_number: string;
    title: string;
    document_type: DocumentType;
    department: Department;
    submitted_by: string;
    current_holder?: string;
    current_holder_department?: string;
    classification: DocumentClassification;
    urgency_justification?: string;
    status: DocumentStatus;
    contact_number?: string;
    file_path?: string;
    qr_code_path?: string;
    ocr_text?: string;
    step_progress: number; // current step 1-5
    total_steps: number; // typically 5
    arta_due_date?: string;
    arta_days_left?: number; // positive = days remaining, negative = overdue
    arta_threshold?: 3 | 7 | 20;
    submitted_at: string;
    completed_at?: string;
    created_at: string;
    updated_at: string;
    linked_document?: string;
    version?: string;
    sender?: string;
};

// ── Routing Slip ────────────────────────────────────────────────────
export type RoutingSlip = {
    id: number;
    document_id: number;
    document?: Document;
    from_user_id?: number;
    from_user: string;
    to_user_id?: number;
    to_user: string;
    from_department_id?: number;
    from_department: string;
    to_department_id?: number;
    to_department: string;
    instruction: string;
    action: 'forward' | 'return' | 'reject' | 'endorse';
    status: 'active' | 'completed' | 'returned';
    created_at: string;
};

// ── Digital Signature ───────────────────────────────────────────────
export type DigitalSignature = {
    id: number;
    signed_by_user_id: number;
    user_name: string;
    document_id: number;
    signature_image?: string;
    action_type?: string;
    signed_at: string;
};

// ── ARTA Escalation ─────────────────────────────────────────────────
export type EscalationLevel = 'warning' | 'critical' | 'overdue';

export type ArtaEscalation = {
    id: number;
    document_id: number;
    document?: Document;
    arta_threshold: 3 | 7 | 20;
    days_elapsed: number;
    escalation_level: EscalationLevel;
    notified_user: string;
    notification_sent: boolean;
    resolved: boolean;
    escalated_at: string;
    resolved_at?: string;
};

// ── Audit Trail ─────────────────────────────────────────────────────
export type AuditTrailEntry = {
    id?: number;
    audit_id?: number;
    category?: 'system' | 'action' | string;
    document_id?: number | null;
    user_id?: number | null;
    user?: string;
    user_name?: string;
    user_role: string;
    department?: string | null;
    document_ref?: string | null;
    action: string;
    description: string;
    /** Sent to the Admin only */
    ip_address?: string | null;
    timestamp: string;
    formatted_time?: string;
};

// ── SMS Notification ────────────────────────────────────────────────
export type SmsNotification = {
    id: number;
    document_id?: number | null;
    document_ref: string | null;
    notification_type?: string | null;
    recipient_name: string;
    mobile_number: string;
    message: string;
    status: 'queued' | 'sending' | 'pending' | 'sent' | 'failed' | 'refunded' | 'simulated' | 'skipped' | 'invalid_number';
    simulation?: boolean;
    attempts?: number;
    provider_message_id?: string | null;
    error_message?: string | null;
    sent_at?: string | null;
    created_at: string;
};

// ── Email Notification (admin Email Dashboard; the address arrives masked) ──
export type EmailNotification = {
    id: number;
    document_ref: string | null;
    notification_type: string;
    // dlp: a LeakShield alert recipient
    recipient_type: 'staff' | 'applicant' | 'test' | 'dlp';
    recipient_name: string;
    recipient_email: string;
    subject: string;
    status: 'queued' | 'sending' | 'sent' | 'failed' | 'deferred' | 'skipped' | 'invalid_email' | 'disabled';
    attempts: number;
    error_message: string | null;
    sent_at: string | null;
    created_at: string;
    retryable: boolean;
};

// ── Document Comment ────────────────────────────────────────────────
export type DocumentComment = {
    id: number;
    document_id: number;
    user: string;
    user_role: UserRole;
    comment: string;
    is_anchored: boolean;
    created_at: string;
};

// ── Dashboard Stats ─────────────────────────────────────────────────
export type DashboardStats = {
    total_documents: number;
    completed: number;
    in_progress: number;
    returned: number;
    pending: number;
    escalated: number;
    completion_rate: number;
};

// ── Chart Data ──────────────────────────────────────────────────────
export type BottleneckData = {
    stage: string;
    count: number;
};

export type StatusDistribution = {
    label: string;
    value: number;
    color: string;
};

// ── Page Props ──────────────────────────────────────────────────────
export type TrackngoUser = {
    id: number;
    name: string;
    email: string;
    role: UserRole;
    department?: Department;
    avatar?: string;
    phone?: string;
    is_active: boolean;
};
