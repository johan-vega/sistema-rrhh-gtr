// =====================================================
// USER & AUTH MODELS
// =====================================================

export type WorkerType = 'OBRERO' | 'EMPLEADO';
export interface WorkerPersonalDetails {
  can_request_vacation?: boolean;
  dni_address?: string | null;
  emergency_phone?: string | null;
  worker_type?: WorkerType | null;
  birth_date?: string | null;
  hire_date?: string | null;
  has_photo?: boolean;
}

export interface LoginCredentials {
  email: string;
  password: string;
}

export interface AuthResponse {
  success: boolean;
  message: string;
  data: {
    user: User;
    token: string;
  };
}

export interface User extends WorkerPersonalDetails {
  id: number;
  name: string;
  last_name: string;
  full_name: string;
  email: string;
  role: UserRole;
  dni: string;
  area?: Area;
  position?: Position;
  address?: string;
  phone?: string;
  active: boolean;
}

export type UserRole = 'worker' | 'hr';

export interface ProfileUpdatePayload extends Pick<WorkerPersonalDetails, 'dni_address' | 'emergency_phone'> {
  address?: string;
  phone?: string;
}

// =====================================================
// AREA & POSITION
// =====================================================

export interface Area {
  id: number;
  name: string;
  description?: string;
  max_simultaneous_permissions?: number | null;
  monthly_permission_limit?: number | null;
  monthly_absence_limit?: number | null;
  active: boolean;
}

export interface Position {
  id: number;
  name: string;
  active: boolean;
}

// =====================================================
// CATEGORY
// =====================================================

export interface RequestCategory {
  is_vacation?: boolean;
  can_submit?: boolean;
  id: number;
  name: string;
  description?: string;
  requires_document: boolean;
  minimum_advance_days: number;
  unrestricted_dates?: boolean;
  maximum_past_days?: number;
  is_absence?: boolean;
  active: boolean;
}

// =====================================================
// LEAVE REQUEST
// =====================================================

export type RequestStatus = 'PENDING' | 'APPROVED' | 'REJECTED' | 'CANCELLED';

export interface LeaveRequest {
  documents?: RequestDocument[];
  id: number;
  employee_id: number;
  employee?: Worker;
  category: RequestCategory;
  start_date: string;
  end_date: string;
  reason: string;
  status: RequestStatus;
  request_date: string;
  response_date?: string;
  document_url?: string;
  document_name?: string;
  rrhh_observation?: string;
  history?: RequestHistoryEntry[];
}

export interface RequestHistoryEntry {
  id: number;
  action: string;
  description: string;
  user_name: string;
  created_at: string;
}

export interface RequestDocument {
  source?: 'WORKER' | 'HR';
  id: number;
  original_name: string;
  download_url: string;
  mime_type?: string;
  size?: number;
}

export interface CreateRequestPayload {
  category_id: number;
  start_date: string;
  end_date: string;
  reason: string;
  document?: File;
  documents?: File[];
}

export interface RejectRequestPayload {
  observation: string;
}

// =====================================================
// WORKER (RRHH view of employee)
// =====================================================

export interface Worker extends WorkerPersonalDetails {
  id: number;
  name: string;
  last_name: string;
  full_name: string;
  email: string;
  dni: string;
  area?: Area;
  position?: Position;
  address?: string;
  phone?: string;
  monthly_permission_limit?: number | null;
  monthly_absence_limit?: number | null;
  active: boolean;
  created_at?: string;
}

export interface CreateWorkerPayload extends WorkerPersonalDetails {
  photo?: File;
  name: string;
  last_name: string;
  dni: string;
  email: string;
  area_id: number;
  position_id: number;
  address?: string;
  phone?: string;
  monthly_permission_limit?: number | null;
  monthly_absence_limit?: number | null;
  password: string;
}

export interface UpdateWorkerPayload extends WorkerPersonalDetails {
  password?: string;
  password_confirmation?: string;
  photo?: File;
  name?: string;
  last_name?: string;
  dni?: string;
  email?: string;
  area_id?: number;
  position_id?: number;
  address?: string;
  phone?: string;
  monthly_permission_limit?: number | null;
  monthly_absence_limit?: number | null;
}

// =====================================================
// CALENDAR
// =====================================================

export interface CalendarEvent {
  id: number;
  title: string;
  start_date: string;
  end_date: string;
  category: string;
  status: RequestStatus;
  employee_name?: string;
}

// =====================================================
// NOTIFICATION
// =====================================================

export interface AppNotification {
  id: string | number;
  title: string;
  message: string;
  read: boolean;
  created_at: string;
  request_id?: number;
}

// =====================================================
// API RESPONSE WRAPPERS
// =====================================================

export interface ApiResponse<T> {
  success: boolean;
  message: string;
  data: T;
}

export interface PaginatedResponse<T> {
  success: boolean;
  message: string;
  data: {
    items: T[];
    total: number;
    page: number;
    per_page: number;
  };
}

// =====================================================
// HR DASHBOARD
// =====================================================

export interface HrDashboardStats {
  pending: number;
  approved: number;
  rejected: number;
  cancelled: number;
  recent_requests: LeaveRequest[];
}

export interface AreaAvailabilityDate {
  date: string;
  approved_count: number;
  limit: number | null;
  available: boolean;
}

export interface AreaAvailabilitySummary {
  blocked_dates: string[];
  dates: AreaAvailabilityDate[];
  is_exempt: boolean;
}

// =====================================================
// FILTERS
// =====================================================

export interface RequestFilters {
  search?: string;
  category_id?: number;
  status?: RequestStatus | '';
  start_date?: string;
  end_date?: string;
}

// =====================================================
// REPORTES DE RRHH
// =====================================================

export interface HrReportSummary {
  total: number;
  pending: number;
  approved: number;
  rejected: number;
  cancelled: number;
}

export interface HrRequestReport {
  summary: HrReportSummary;
  items: LeaveRequest[];
}

export interface HrReportFilters {
  from?: string;
  to?: string;
  worker_id?: number | '';
  area_id?: number | '';
  category_id?: number | '';
  status?: RequestStatus | '';
}

export interface HrRequestAnalytics {
  total: number;
  approved: number;
  rejected: number;
  series: Array<{ label: string; value: number; color: string }>;
}
