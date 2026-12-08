import api from '@/config/axios';

export type AdminTrafficFineMetrics = {
    lookup_today: number;
    lookup_month: number;
    cache_hits: number;
    cache_misses: number;
    provider_requests: number;
    provider_errors: number;
    average_provider_latency_ms: number | null;
    users: number;
    api_request_price: number;
    api_v2_request_price: number;
    api_requests_today: number;
    api_requests_month: number;
    api_paid_requests_total: number;
    api_revenue_today: string;
    api_revenue_month: string;
    api_revenue_total: string;
    api_cost_today: string;
    api_cost_month: string;
    api_cost_total: string;
    api_profit_today: string;
    api_profit_month: string;
    api_profit_total: string;
    package_revenue: {
        today: string;
        week: string;
        month: string;
        total: string;
    };
    wallet_deposits: {
        today: string;
        week: string;
        month: string;
    };
    api_chart: AdminApiUsageDaily[];
};

export type AdminTrafficFineReportDaily = {
    date: string;
    label: string;
    total: number;
    completed: number;
    provider_errors: number;
    cache_hits: number;
    negative_cache_hits: number;
};

export type AdminTrafficFineReportBreakdown = {
    key: string;
    label: string;
    total: number;
    percentage: number;
};

export type AdminTrafficFineReport = {
    period: {
        days: number;
        from: string;
        to: string;
    };
    summary: {
        total_lookups: number;
        unique_plates: number;
        completed_lookups: number;
        violation_lookups: number;
        no_violation_lookups: number;
        provider_errors: number;
        cache_hits: number;
        negative_cache_hits: number;
        cache_misses: number;
        cache_hit_rate: number;
        completion_rate: number;
        provider_requests: number;
        average_provider_latency_ms: number | null;
    };
    daily: AdminTrafficFineReportDaily[];
    vehicle_types: AdminTrafficFineReportBreakdown[];
    sources: AdminTrafficFineReportBreakdown[];
    recent_errors: Array<{
        id: number;
        plate: string;
        vehicle_type: string;
        api_version: 'v1' | 'v2';
        provider: string | null;
        source: string;
        provider_latency_ms: number | null;
        created_at: string;
    }>;
};

export type AdminApiUsageDaily = {
    date: string;
    label: string;
    requests: number;
    amount: string;
    cost: string;
    profit: string;
};

export type AdminApiBilling = {
    api_request_price: number;
    api_v2_request_price: number;
    api_request_cost: number;
    api_v2_request_cost: number;
    api_v1_enabled: boolean;
    api_v2_enabled: boolean;
    api_v2_provider_version: 'v1' | 'v2';
    api_v1_description: string;
    api_v2_description: string;
    summary: {
        total_requests: number;
        charged_requests: number;
        failed_requests: number;
        total_amount: string;
        total_cost: string;
        total_profit: string;
        requests_today: number;
        amount_today: string;
        cost_today: string;
        profit_today: string;
        requests_month: number;
        amount_month: string;
        cost_month: string;
        profit_month: string;
    };
    chart: AdminApiUsageDaily[];
};

export type AdminCachedPlate = {
    id: number;
    plate: string;
    vehicle_type: string;
    api_version: 'v1' | 'v2';
    status: string;
    violation_count: number;
    provider: string;
    checked_at: string;
    expires_at: string;
    remaining_seconds: number;
    cache_duration_seconds: number;
    cache_state: 'active' | 'expiring' | 'expired';
    lookup_count: number;
    positive_cache_hits: number;
    provider_requests: number;
    provider_errors: number;
    cache_hit_rate: number;
    last_lookup_at: string | null;
};

export type AdminCachedPlateFilters = {
    days: 7 | 30 | 90;
    search: string;
    state: 'all' | 'active' | 'expiring' | 'expired';
    vehicle_type: '' | 'car' | 'motorbike' | 'electric_motorbike';
    status: '' | 'success' | 'no_violation';
    sort: 'lookup_count' | 'last_lookup_at' | 'expires_at' | 'checked_at' | 'plate';
    direction: 'asc' | 'desc';
    per_page: number;
    page: number;
};

export type AdminCachedPlateResponse = {
    server_time: string;
    period: { days: number; from: string; to: string };
    cache: { store: string; configured_ttl_seconds: number };
    items: AdminCachedPlate[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
    summary: {
        total_entries: number;
        active_entries: number;
        expiring_entries: number;
        expired_entries: number;
        violation_entries: number;
        period_lookups: number;
        period_positive_cache_hits: number;
        period_provider_requests: number;
        positive_cache_hit_rate: number;
    };
};

export type AdminLookupLog = {
    id: number;
    user: { username: string; email: string | null } | null;
    plate: string;
    vehicle_type: string;
    api_version: 'v1' | 'v2';
    source: string;
    cache_hit: boolean;
    provider: string | null;
    provider_latency_ms: number | null;
    status: string;
    ip: string | null;
    created_at: string;
};

export type AdminLookupLogResponse = {
    logs: Paginated<AdminLookupLog>;
    summary: {
        total: number;
        completed: number;
        provider_errors: number;
        affected_users: number;
        anonymous_requests: number;
        affected_anonymous_ips: number;
        first_failure_at: string | null;
        last_failure_at: string | null;
    };
};

export type AdminProviderStatus = {
    name: string;
    label: string;
    driver: string;
    deletable: boolean;
    enabled: boolean;
    priority: number;
    url: string;
    timeout: number;
    connect_timeout: number;
    retry_times: number;
    retry_sleep_ms: number;
    status: string;
    url_configured: boolean;
    credential_configured: boolean;
    last_error: string | null;
    token?: string;
    assigned_versions: Array<'v1' | 'v2'>;
    supported_versions: Array<'v1' | 'v2'>;
};

export type ProviderRouting = Record<'v1' | 'v2', { provider: string; api_version: 'v1' | 'v2' }>;
export type ProviderMetrics = { requests: number; errors: number; success_rate: number | null; latency_ms: number | null };

export type AdminProviderOverview = {
    active_provider: string | null;
    drivers: string[];
    providers: AdminProviderStatus[];
    routing: ProviderRouting;
    driver_options: Array<{ name: string; label: string; url: string }>;
    operations: { from: string; to: string; summary: ProviderMetrics; providers: Record<string, ProviderMetrics> };
};

export type AdminProviderUpdate = Pick<AdminProviderStatus, 'enabled' | 'url' | 'timeout' | 'connect_timeout' | 'retry_times' | 'retry_sleep_ms'> & {
    label?: string;
    token?: string;
};

export type AdminProviderStore = AdminProviderUpdate & {
    label: string;
    code: string;
    driver: string;
    token: string;
};

export type AdminProviderBalance = {
    balance: string;
    currency: string;
    fetched_at: string;
};

export type AdminAdSlot = {
    id: number;
    name: string;
    code: string | null;
    enabled: boolean;
    device: 'all' | 'desktop' | 'mobile';
    start_at: string | null;
    end_at: string | null;
};

type Paginated<T> = { data: T[]; current_page: number; last_page: number; total: number };

export const adminTrafficFineService = {
    async overview(): Promise<AdminTrafficFineMetrics> {
        const response = await api.get('/api/admin-api/traffic-fines/overview');
        return response.data.data.metrics as AdminTrafficFineMetrics;
    },
    async report(days = 30): Promise<AdminTrafficFineReport> {
        const response = await api.get('/api/admin-api/traffic-fines/report', { params: { days } });
        return response.data.data as AdminTrafficFineReport;
    },
    async results(params: Partial<AdminCachedPlateFilters> = {}): Promise<AdminCachedPlateResponse> {
        const response = await api.get('/api/admin-api/traffic-fines/results', { params });
        return response.data.data as AdminCachedPlateResponse;
    },
    async logs(params: Record<string, unknown> = {}): Promise<AdminLookupLogResponse> {
        const response = await api.get('/api/admin-api/traffic-fines/logs', { params });
        return response.data.data as AdminLookupLogResponse;
    },
    async provider(): Promise<AdminProviderOverview> {
        const response = await api.get('/api/admin-api/traffic-fines/provider');
        return response.data.data as AdminProviderOverview;
    },
    async updateProvider(provider: string, payload: AdminProviderUpdate): Promise<void> {
        await api.patch(`/api/admin-api/traffic-fines/provider/${encodeURIComponent(provider)}`, payload);
    },
    async updateProviderRouting(payload: ProviderRouting): Promise<void> {
        await api.put('/api/admin-api/traffic-fines/provider-routing', payload);
    },
    async createProvider(payload: AdminProviderStore): Promise<AdminProviderStatus> {
        const response = await api.post('/api/admin-api/traffic-fines/provider', payload);
        return response.data.data as AdminProviderStatus;
    },
    async deleteProvider(provider: string): Promise<void> {
        await api.delete(`/api/admin-api/traffic-fines/provider/${encodeURIComponent(provider)}`);
    },
    async providerBalance(provider: string, refresh = false): Promise<AdminProviderBalance> {
        const response = await api.get(`/api/admin-api/traffic-fines/provider/${encodeURIComponent(provider)}/balance`, {
            params: { refresh: refresh ? 1 : 0 },
        });
        return response.data.data as AdminProviderBalance;
    },
    async billing(): Promise<AdminApiBilling> {
        const response = await api.get('/api/admin-api/traffic-fines/billing');
        return response.data.data as AdminApiBilling;
    },
    async updateBilling(
        apiRequestPrice: number,
        apiV2RequestPrice: number,
        apiRequestCost: number,
        apiV2RequestCost: number,
        apiV1Description: string,
        apiV2Description: string,
        apiV1Enabled: boolean,
        apiV2Enabled: boolean,
        apiV2ProviderVersion: 'v1' | 'v2',
    ): Promise<AdminApiBilling> {
        const response = await api.put('/api/admin-api/traffic-fines/billing', {
            api_request_price: apiRequestPrice,
            api_v2_request_price: apiV2RequestPrice,
            api_request_cost: apiRequestCost,
            api_v2_request_cost: apiV2RequestCost,
            api_v1_description: apiV1Description,
            api_v2_description: apiV2Description,
            api_v1_enabled: apiV1Enabled,
            api_v2_enabled: apiV2Enabled,
            api_v2_provider_version: apiV2ProviderVersion,
        });
        return response.data.data as AdminApiBilling;
    },
    async adSlots(): Promise<AdminAdSlot[]> {
        const response = await api.get('/api/admin-api/traffic-fines/ad-slots');
        return response.data.data.slots as AdminAdSlot[];
    },
    async saveAdSlot(payload: Omit<AdminAdSlot, 'id'>, id?: number): Promise<AdminAdSlot> {
        const response = id
            ? await api.patch(`/api/admin-api/traffic-fines/ad-slots/${id}`, payload)
            : await api.post('/api/admin-api/traffic-fines/ad-slots', payload);
        return response.data.data as AdminAdSlot;
    },
    async deleteAdSlot(id: number): Promise<void> {
        await api.delete(`/api/admin-api/traffic-fines/ad-slots/${id}`);
    },
};
