export interface TenantSummary {
    name: string;
    slug: string;
    timezone: string;
}

export interface ServiceSummary {
    id: number;
    name: string;
    duration_min: number;
    price: number;
}

export interface StaffSummary {
    id: number;
    title: string;
    color: string;
}

export type AppointmentStatusValue = 'booked' | 'done' | 'cancelled' | 'no_show';

export interface AppointmentSummary {
    id: number;
    status: AppointmentStatusValue;
    starts_at: string;
    ends_at?: string;
    service_name: string | null;
    staff_title: string | null;
    client_name: string | null;
}

export interface ConfirmationAppointment {
    id: number;
    status: AppointmentStatusValue;
    starts_at: string;
    service_id: number;
    staff_id: number;
    service_name: string | null;
    staff_title: string | null;
    client_name: string | null;
}

export interface AuditEntry {
    id: number;
    action: string;
    subject_type: string;
    subject_id: number;
    user_id: number | null;
    actor: string;
    diff_json: Record<string, unknown>;
    created_at: string;
}

export interface Paginated<T> {
    data: T[];
    links: { first: string | null; last: string | null; prev: string | null; next: string | null };
    current_page: number;
    last_page: number;
}
