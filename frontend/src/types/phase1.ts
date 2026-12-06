export interface PaginationMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface PaginatedResponse<T> {
  items: T[];
  pagination: PaginationMeta;
}

export interface ListQueryParams {
  page?: number;
  per_page?: number;
  keyword?: string;
  search?: string;
  [key: string]: unknown;
}

export interface TenantItem {
  id: number;
  code: string;
  name: string;
  status: 'active' | 'inactive' | 'suspended' | string;
  default_currency: string;
  default_timezone: string;
  settings: Record<string, unknown> | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface TenantUpsertPayload {
  code: string;
  name: string;
  status?: string;
  default_currency: string;
  default_timezone: string;
  settings?: Record<string, unknown> | null;
}

export interface MenuNode {
  id: number;
  name: string;
  route_path: string | null;
  component: string | null;
  icon: string | null;
  sort_order: number;
  i18n_key: string | null;
  children?: MenuNode[];
}

export interface ResolvedDataScope {
  mode: 'all' | 'custom';
  source: string;
  platform_ids: number[];
  store_ids: number[];
  ad_account_ids: number[];
  sku_list: string[];
  campaign_ids: number[];
}

export interface UserRoleRef {
  id: number;
  name: string;
  display_name?: string | null;
}

export interface UserProfile {
  id: number;
  tenant_id: number | null;
  department_id: number | null;
  department_name?: string | null;
  name: string;
  email: string;
  is_platform_admin: boolean;
  status: 'active' | 'inactive' | string;
  locale: 'zh-CN' | 'en-US' | string;
  theme: 'light' | 'dark' | string;
  timezone: string;
  last_login_at: string | null;
  roles?: Array<UserRoleRef | string>;
  role_ids?: number[];
  created_at?: string | null;
  updated_at?: string | null;
}

export interface AuthSessionPayload {
  user: UserProfile;
  active_tenant: TenantItem | null;
  available_tenants: TenantItem[];
  roles: string[];
  permissions: string[];
  menus: MenuNode[];
  data_scope: ResolvedDataScope;
}

export interface LoginPayload {
  email: string;
  password: string;
}

export interface LoginResponsePayload extends AuthSessionPayload {
  token: string;
  token_type: string;
}

export interface UpdatePreferencesPayload {
  locale?: 'zh-CN' | 'en-US';
  theme?: 'light' | 'dark';
  timezone?: string;
}

export interface DepartmentItem {
  id: number;
  tenant_id: number;
  parent_id: number | null;
  name: string;
  leader_user_id: number | null;
  leader_name?: string | null;
  sort_order: number;
  users_count?: number;
  children?: DepartmentItem[];
  created_at?: string | null;
  updated_at?: string | null;
}

export interface DepartmentUpsertPayload {
  parent_id?: number | null;
  name: string;
  leader_user_id?: number | null;
  sort_order?: number;
}

export interface UserListQuery extends ListQueryParams {
  status?: string;
  department_id?: number;
  role_id?: number;
}

export interface UserCreatePayload {
  name: string;
  email: string;
  password: string;
  department_id?: number | null;
  status?: string;
  locale?: 'zh-CN' | 'en-US';
  theme?: 'light' | 'dark';
  timezone?: string;
  role_ids?: number[];
  roles?: string[];
}

export interface UserUpdatePayload {
  name?: string;
  email?: string;
  password?: string | null;
  department_id?: number | null;
  status?: string;
  locale?: 'zh-CN' | 'en-US';
  theme?: 'light' | 'dark';
  timezone?: string;
  role_ids?: number[];
  roles?: string[];
}

export interface RoleItem {
  id: number;
  tenant_id: number;
  name: string;
  display_name: string | null;
  description: string | null;
  is_system: boolean;
  permissions: string[];
  permission_ids?: number[];
  users_count?: number;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface RoleUpsertPayload {
  name: string;
  display_name?: string | null;
  description?: string | null;
  permission_ids?: number[];
  permissions?: string[];
}

export interface PermissionTreeNode {
  id: number;
  name: string;
  type: 'menu' | 'button' | 'api';
  parent_id: number | null;
  route_path: string | null;
  component: string | null;
  icon: string | null;
  sort_order: number;
  i18n_key: string | null;
  children?: PermissionTreeNode[];
}

export interface DataScopeItem {
  id: number;
  tenant_id: number;
  subject_type: 'role' | 'department' | 'user';
  subject_id: number;
  subject_name?: string | null;
  scope_mode: 'all' | 'custom';
  platform_ids: number[];
  store_ids: number[];
  ad_account_ids: number[];
  sku_list: string[];
  campaign_ids: number[];
  updated_at?: string | null;
}

export interface DataScopeQuery extends ListQueryParams {
  subject_type?: 'role' | 'department' | 'user';
  subject_id?: number;
}

export interface DataScopeUpsertPayload {
  subject_type: 'role' | 'department' | 'user';
  subject_id: number;
  scope_mode: 'all' | 'custom';
  platform_ids: number[];
  store_ids: number[];
  ad_account_ids: number[];
  sku_list?: string[];
  campaign_ids?: number[];
}

export interface AuditLogDiffEntry {
  before: unknown;
  after: unknown;
}

export interface AuditLogItem {
  id: number;
  tenant_id: number | null;
  actor_type: 'human' | 'rule' | 'system' | 'external_sync';
  user_id: number | null;
  actor_name: string;
  module: string;
  action: string;
  auditable_type: string;
  auditable_id: number | string | null;
  before_snapshot: Record<string, unknown> | null;
  after_snapshot: Record<string, unknown> | null;
  diff: Record<string, AuditLogDiffEntry> | null;
  execution_status: 'success' | 'failed' | 'pending_approval';
  api_latency_ms: number | null;
  error_message: string | null;
  ip_address: string | null;
  trace_id: string | null;
  created_at: string;
}

export interface AuditLogQuery extends ListQueryParams {
  actor_type?: 'human' | 'rule' | 'system' | 'external_sync' | string;
  module?: string;
  action?: string;
  execution_status?: 'success' | 'failed' | 'pending_approval' | string;
  date_from?: string;
  date_to?: string;
  trace_id?: string;
}

export interface AdPlatformItem {
  id: number;
  code: string;
  name: string;
  is_enabled: boolean;
  capabilities: Record<string, unknown> | null;
  adapter_class: string | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface AdPlatformUpdatePayload {
  is_enabled?: boolean;
  capabilities?: Record<string, unknown> | null;
}

export interface StoreItem {
  id: number;
  tenant_id: number;
  platform_id: number;
  platform_code?: string | null;
  platform_name?: string | null;
  code: string;
  name: string;
  marketplace: string;
  seller_type: '3p_seller' | '1p_supplier' | string;
  seller_id: string | null;
  currency: string;
  timezone: string;
  status: 'active' | 'inactive' | string;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface StoreListQuery extends ListQueryParams {
  platform_id?: number;
  marketplace?: string;
  seller_type?: string;
  status?: string;
}

export interface StoreUpsertPayload {
  platform_id: number;
  code: string;
  name: string;
  marketplace: string;
  seller_type: string;
  seller_id?: string | null;
  currency: string;
  timezone: string;
  status?: string;
}

export interface PlatformCredentialItem {
  id: number;
  tenant_id: number;
  platform_id: number;
  platform_name?: string | null;
  name: string;
  auth_type: string;
  masked_credentials: Record<string, string>;
  status: 'active' | 'invalid' | 'expired' | 'inactive' | string;
  expires_at: string | null;
  last_verified_at: string | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface CredentialListQuery extends ListQueryParams {
  platform_id?: number;
  status?: string;
}

export interface CredentialUpsertPayload {
  platform_id: number;
  name: string;
  auth_type: string;
  credentials?: Record<string, string>;
  status?: string;
  expires_at?: string | null;
}

export interface CredentialTestResult {
  success: boolean;
  status: string;
  message: string;
  checked_at?: string | null;
  latency_ms?: number | null;
  credential?: PlatformCredentialItem;
}

export interface AdAccountItem {
  id: number;
  tenant_id: number;
  platform_id: number;
  platform_name?: string | null;
  store_id: number;
  store_name?: string | null;
  credential_id: number | null;
  credential_name?: string | null;
  external_id: string;
  name: string;
  account_type: '3p_seller' | '1p_supplier' | string;
  brand: string | null;
  product_line: string | null;
  owner_user_id: number | null;
  owner_name?: string | null;
  marketplace: string;
  currency: string;
  timezone: string;
  status: 'active' | 'paused' | 'inactive' | string;
  sync_status: string;
  last_synced_at: string | null;
  extra_attributes?: Record<string, unknown> | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface AdAccountListQuery extends ListQueryParams {
  platform_id?: number;
  store_id?: number;
  account_type?: string;
  marketplace?: string;
  brand?: string;
  owner_user_id?: number;
  status?: string;
}

export interface AdAccountUpsertPayload {
  platform_id: number;
  store_id: number;
  credential_id?: number | null;
  external_id: string;
  name: string;
  account_type: string;
  brand?: string | null;
  product_line?: string | null;
  owner_user_id?: number | null;
  marketplace: string;
  currency: string;
  timezone: string;
  status?: string;
  extra_attributes?: Record<string, unknown> | null;
}

export interface ExchangeRateItem {
  id: number;
  tenant_id: number | null;
  from_currency: string;
  to_currency: string;
  rate: string | number;
  effective_date: string;
  is_global?: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface ExchangeRateListQuery extends ListQueryParams {
  from_currency?: string;
  to_currency?: string;
}

export interface ExchangeRateUpsertPayload {
  from_currency: string;
  to_currency: string;
  rate: string | number;
  effective_date: string;
}

export interface TenantSettingsUpdatePayload {
  name?: string;
  default_currency?: string;
  default_timezone?: string;
  settings?: Record<string, unknown> | null;
}

export interface SystemDictionaryItem {
  id: number;
  tenant_id: number | null;
  group_code: string;
  item_key: string;
  label_zh: string;
  label_en: string;
  sort_order: number;
  is_active: boolean;
  extra: Record<string, unknown> | null;
  is_global?: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface DictionaryListQuery extends ListQueryParams {
  group_code?: string;
  is_active?: boolean;
}

export interface DictionaryUpsertPayload {
  group_code: string;
  item_key: string;
  label_zh: string;
  label_en: string;
  sort_order?: number;
  is_active?: boolean;
  extra?: Record<string, unknown> | null;
}
