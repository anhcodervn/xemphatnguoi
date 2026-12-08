<script setup lang="ts">
import Modal from '@/components/shared/Modal/index.vue';
import {
    adminTrafficFineService,
    type AdminProviderOverview,
    type AdminProviderStatus,
    type AdminProviderStore,
    type ProviderRouting,
} from '@/services/admin-traffic-fine.service';
import { isAxiosError } from 'axios';
import {
    Activity,
    Check,
    CheckCircle2,
    ChevronDown,
    Clock3,
    Database,
    KeyRound,
    Pencil,
    Plus,
    RefreshCw,
    Search,
    ShieldCheck,
    Trash2,
    TriangleAlert,
    X,
} from 'lucide-vue-next';
import Swal from 'sweetalert2';
import { computed, onMounted, ref } from 'vue';

type Version = 'v1' | 'v2';
type ProviderRow = AdminProviderStatus & {
    balance: string | null;
    balance_loading: boolean;
    balance_error: string;
    balance_checked_at: string | null;
};
const overview = ref<AdminProviderOverview | null>(null);
const providers = ref<ProviderRow[]>([]);
const loading = ref(true);
const loadError = ref('');
const notice = ref('');
const search = ref('');
const filter = ref('all');
const versions: Version[] = ['v1', 'v2'];
const routing = ref<ProviderRouting>({ v1: { provider: '', api_version: 'v1' }, v2: { provider: '', api_version: 'v2' } });
const routingSaving = ref(false);
const routingErrors = ref<Record<string, string[]>>({});
const routingError = ref('');
const routingDirty = computed(() => !!overview.value && JSON.stringify(routing.value) !== JSON.stringify(overview.value.routing));
const configured = computed(() => providers.value.filter((provider) => provider.status === 'configured'));
const attentionCount = computed(() => providers.value.filter((provider) => provider.status !== 'configured' || provider.balance_error).length);
const summary = computed(() => overview.value?.operations.summary);
const driverOptions = computed(() => overview.value?.driver_options ?? []);
const filteredProviders = computed(() =>
    providers.value.filter((provider) => {
        const matches = `${provider.label} ${provider.name} ${provider.driver}`
            .toLocaleLowerCase('vi')
            .includes(search.value.toLocaleLowerCase('vi'));
        return (
            matches &&
            (filter.value === 'all' ||
                (filter.value === 'assigned' && provider.assigned_versions.length > 0) ||
                (filter.value === 'attention' && (provider.status !== 'configured' || !!provider.balance_error)))
        );
    }),
);
const formatNumber = (value: number): string => new Intl.NumberFormat('vi-VN').format(value);
const formatTime = (value: string | null): string => (value ? new Date(value).toLocaleString('vi-VN') : 'Chưa kiểm tra');
const formatBalance = (value: string | null): string =>
    value === null ? '—' : new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 }).format(Number(value));
const metricsFor = (name: string) => overview.value?.operations.providers[name];
const providerFor = (version: Version) => providers.value.find((provider) => provider.name === routing.value[version].provider);
const driverLabel = (name: string): string => driverOptions.value.find((driver) => driver.name === name)?.label ?? name;
const errorDetails = (error: unknown): { message: string; errors: Record<string, string[]> } =>
    isAxiosError(error)
        ? { message: error.response?.data?.message ?? 'Không thể kết nối. Vui lòng thử lại.', errors: error.response?.data?.errors ?? {} }
        : { message: 'Có lỗi xảy ra. Vui lòng thử lại.', errors: {} };

const loadBalance = async (provider: ProviderRow, refresh = false): Promise<void> => {
    if (provider.status !== 'configured' || provider.balance_loading) return;
    provider.balance_loading = true;
    provider.balance_error = '';
    try {
        const result = await adminTrafficFineService.providerBalance(provider.name, refresh);
        provider.balance = result.balance;
        provider.balance_checked_at = result.fetched_at;
    } catch (error) {
        provider.balance_error = errorDetails(error).message;
    } finally {
        provider.balance_loading = false;
    }
};
const load = async (): Promise<void> => {
    loading.value = true;
    loadError.value = '';
    try {
        const result = await adminTrafficFineService.provider();
        overview.value = result;
        routing.value = structuredClone(result.routing);
        providers.value = result.providers.map((provider) => ({
            ...provider,
            balance: null,
            balance_loading: false,
            balance_error: '',
            balance_checked_at: null,
        }));
        void Promise.allSettled(providers.value.map((provider) => loadBalance(provider)));
    } catch (error) {
        loadError.value = errorDetails(error).message;
    } finally {
        loading.value = false;
    }
};
const resetRouting = (): void => {
    if (overview.value) routing.value = { v1: { ...overview.value.routing.v1 }, v2: { ...overview.value.routing.v2 } };
    routingErrors.value = {};
    routingError.value = '';
};
const changeRouteProvider = (version: Version): void => {
    const provider = providerFor(version);
    if (provider && !provider.supported_versions.includes(routing.value[version].api_version)) routing.value[version].api_version = 'v1';
    routingErrors.value = {};
};
const saveRouting = async (): Promise<void> => {
    routingSaving.value = true;
    routingError.value = '';
    routingErrors.value = {};
    try {
        await adminTrafficFineService.updateProviderRouting(routing.value);
        await load();
        notice.value = 'Đã lưu phân luồng. Các lượt tra cứu tiếp theo sẽ dùng cấu hình mới.';
    } catch (error) {
        const details = errorDetails(error);
        routingErrors.value = details.errors;
        routingError.value = details.message;
    } finally {
        routingSaving.value = false;
    }
};

const showEditorModal = ref(false);
const editingProvider = ref<ProviderRow | null>(null);
const saving = ref(false);
const formError = ref('');
const formErrors = ref<Record<string, string[]>>({});
const showAdvanced = ref(false);
const emptyForm = (): AdminProviderStore => ({
    label: '',
    code: '',
    driver: driverOptions.value[0]?.name ?? 'xephatnguoi',
    enabled: false,
    url: driverOptions.value[0]?.url ?? '',
    token: '',
    timeout: 10,
    connect_timeout: 3,
    retry_times: 2,
    retry_sleep_ms: 200,
});
const form = ref<AdminProviderStore>(emptyForm());
const fieldError = (name: string): string => formErrors.value[name]?.[0] ?? '';
const generateCode = (): void => {
    if (!editingProvider.value)
        form.value.code = `${form.value.driver}_${form.value.label
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[đĐ]/g, 'd')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '_')
            .replace(/^_+|_+$/g, '')}`.slice(0, 64);
};
const changeDriver = (): void => {
    form.value.url = driverOptions.value.find((driver) => driver.name === form.value.driver)?.url ?? '';
    generateCode();
    formErrors.value = {};
};
const openCreateModal = (): void => {
    editingProvider.value = null;
    form.value = emptyForm();
    formErrors.value = {};
    formError.value = '';
    showAdvanced.value = false;
    showEditorModal.value = true;
};
const openEditModal = (provider: ProviderRow): void => {
    editingProvider.value = provider;
    form.value = {
        label: provider.label,
        code: provider.name,
        driver: provider.driver,
        enabled: provider.enabled,
        url: provider.url_configured ? '' : (driverOptions.value.find((driver) => driver.name === provider.driver)?.url ?? ''),
        token: '',
        timeout: provider.timeout,
        connect_timeout: provider.connect_timeout,
        retry_times: provider.retry_times,
        retry_sleep_ms: provider.retry_sleep_ms,
    };
    formErrors.value = {};
    formError.value = '';
    showAdvanced.value = false;
    showEditorModal.value = true;
};
const saveProvider = async (): Promise<void> => {
    saving.value = true;
    formError.value = '';
    formErrors.value = {};
    try {
        const payload = {
            ...form.value,
            label: form.value.label.trim(),
            code: form.value.code.trim(),
            token: form.value.token.trim(),
            url: form.value.url.trim(),
        };
        if (editingProvider.value) await adminTrafficFineService.updateProvider(editingProvider.value.name, payload);
        else await adminTrafficFineService.createProvider(payload);
        showEditorModal.value = false;
        notice.value = editingProvider.value
            ? 'Đã cập nhật tài khoản nguồn.'
            : 'Đã thêm tài khoản. Gán tài khoản cho API v1 hoặc v2 trong phần Phân luồng API.';
        await load();
    } catch (error) {
        const details = errorDetails(error);
        formErrors.value = details.errors;
        formError.value = details.message;
        if (['code', 'url', 'timeout', 'connect_timeout', 'retry_times', 'retry_sleep_ms'].some((key) => details.errors[key]))
            showAdvanced.value = true;
    } finally {
        saving.value = false;
    }
};
const deleteProvider = async (provider: ProviderRow): Promise<void> => {
    const result = await Swal.fire({
        icon: 'warning',
        title: 'Xoá tài khoản nguồn?',
        text: provider.label,
        showCancelButton: true,
        confirmButtonText: 'Xoá tài khoản',
        cancelButtonText: 'Giữ lại',
        confirmButtonColor: '#dc2626',
    });
    if (!result.isConfirmed) return;
    try {
        await adminTrafficFineService.deleteProvider(provider.name);
        await load();
        notice.value = 'Đã xoá tài khoản nguồn.';
    } catch (error) {
        loadError.value = errorDetails(error).message;
    }
};
const advancedSettings = [
    { key: 'timeout' as const, label: 'Thời gian chờ (giây)', min: 1, max: 15 },
    { key: 'connect_timeout' as const, label: 'Chờ kết nối (giây)', min: 1, max: 5 },
    { key: 'retry_times' as const, label: 'Số lần thử tối đa', min: 1, max: 2 },
    { key: 'retry_sleep_ms' as const, label: 'Nghỉ giữa lần thử (ms)', min: 0, max: 2000 },
];
onMounted(load);
</script>

<template>
    <div class="mx-auto grid w-full max-w-[1440px] gap-6 pb-8 text-slate-900">
        <header class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="mb-2 flex items-center gap-2 text-xs font-semibold uppercase tracking-widest text-slate-500">
                    <Database class="h-4 w-4" /> Vận hành API
                </p>
                <h1 class="text-2xl font-bold tracking-tight sm:text-3xl">Nguồn dữ liệu</h1>
                <p class="mt-2 text-sm leading-6 text-slate-500">Quản lý kết nối và chọn nguồn tra cứu riêng cho từng API.</p>
            </div>
            <div class="flex shrink-0 gap-2">
                <button
                    type="button"
                    :disabled="loading || routingDirty || routingSaving"
                    class="provider-button border border-slate-200 bg-white hover:bg-slate-50"
                    @click="load"
                >
                    <RefreshCw class="h-4 w-4" :class="{ 'animate-spin': loading }" /> Làm mới</button
                ><button
                    type="button"
                    :disabled="loading || !overview || routingDirty"
                    class="provider-button bg-indigo-600 text-white hover:bg-indigo-700"
                    @click="openCreateModal"
                >
                    <Plus class="h-4 w-4" /> Thêm tài khoản
                </button>
            </div>
        </header>
        <div
            v-if="notice"
            role="status"
            class="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800"
        >
            <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" /><span class="flex-1">{{ notice }}</span
            ><button type="button" aria-label="Đóng thông báo" @click="notice = ''"><X class="h-4 w-4" /></button>
        </div>
        <div v-if="loadError" role="alert" class="flex items-center gap-3 rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800">
            <TriangleAlert class="h-4 w-4 shrink-0" /><span class="flex-1">{{ loadError }}</span
            ><button type="button" class="font-semibold underline" @click="load">Thử lại</button>
        </div>
        <div v-if="loading && !overview" aria-label="Đang tải thống kê" class="grid animate-pulse gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <div v-for="index in 4" :key="index" class="h-28 rounded-xl bg-slate-100"></div>
        </div>

        <template v-if="overview">
            <section aria-label="Tổng quan vận hành" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div class="provider-panel p-5">
                    <p class="flex items-center justify-between text-sm text-slate-500">Tài khoản sẵn sàng <Database class="h-4 w-4" /></p>
                    <p class="mt-3 text-3xl font-semibold tabular-nums">
                        {{ configured.length }}<span class="text-lg text-slate-400"> / {{ providers.length }}</span>
                    </p>
                    <p class="mt-2 text-xs text-slate-500">Đã cấu hình endpoint và API key</p>
                </div>
                <div class="provider-panel p-5">
                    <p class="flex items-center justify-between text-sm text-slate-500">Tra cứu qua nguồn · hôm nay <Activity class="h-4 w-4" /></p>
                    <p class="mt-3 text-3xl font-semibold tabular-nums">{{ formatNumber(summary?.requests ?? 0) }}</p>
                    <p class="mt-2 text-xs text-slate-500">Không gồm lượt đọc bộ nhớ đệm</p>
                </div>
                <div class="provider-panel p-5">
                    <p class="flex items-center justify-between text-sm text-slate-500">Thành công · hôm nay <ShieldCheck class="h-4 w-4" /></p>
                    <p class="mt-3 text-3xl font-semibold tabular-nums">{{ summary?.success_rate == null ? '—' : `${summary.success_rate}%` }}</p>
                    <p class="mt-2 text-xs text-slate-500">
                        {{ summary?.requests ? 'Trên các lượt tra cứu qua nguồn' : 'Chưa có lượt tra cứu để tính tỷ lệ' }}
                    </p>
                </div>
                <div class="provider-panel p-5">
                    <p class="flex items-center justify-between text-sm text-slate-500">Lượt lỗi · hôm nay <TriangleAlert class="h-4 w-4" /></p>
                    <p class="mt-3 text-3xl font-semibold tabular-nums" :class="{ 'text-rose-600': summary?.errors }">
                        {{ formatNumber(summary?.errors ?? 0) }}
                    </p>
                    <p class="mt-2 text-xs text-slate-500">
                        {{
                            summary?.latency_ms != null ? `Phản hồi trung bình: ${formatNumber(summary.latency_ms)} ms` : 'Chưa có thời gian phản hồi'
                        }}
                    </p>
                </div>
            </section>

            <section aria-labelledby="routing-heading" class="provider-panel overflow-hidden">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4 sm:px-6">
                    <div>
                        <h2 id="routing-heading" class="font-semibold">Phân luồng API</h2>
                        <p class="mt-1 text-sm text-slate-500">Mỗi API sử dụng một tài khoản nguồn độc lập.</p>
                    </div>
                    <span v-if="routingDirty" class="rounded-md bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700">Có thay đổi chưa lưu</span
                    ><span v-else class="flex items-center gap-1.5 text-xs text-slate-500"><Check class="h-3.5 w-3.5" /> Cấu hình đang áp dụng</span>
                </div>
                <form @submit.prevent="saveRouting">
                    <div class="grid divide-y divide-slate-100 lg:grid-cols-2 lg:divide-x lg:divide-y-0">
                        <div v-for="version in versions" :key="version" class="grid content-start gap-4 p-5 sm:p-6">
                            <div class="flex items-center gap-3">
                                <span
                                    class="flex h-10 w-10 items-center justify-center rounded-lg bg-indigo-50 text-sm font-bold uppercase text-indigo-700"
                                    >{{ version }}</span
                                >
                                <div>
                                    <h3 class="text-sm font-semibold">API {{ version }} của hệ thống</h3>
                                    <p class="mt-0.5 text-xs text-slate-500">
                                        {{ version === 'v1' ? 'Tra cứu tiêu chuẩn' : 'Tra cứu phiên bản nâng cao' }}
                                    </p>
                                </div>
                            </div>
                            <div>
                                <label :for="`route-provider-${version}`" class="provider-label">Tài khoản nguồn</label
                                ><select
                                    :id="`route-provider-${version}`"
                                    v-model="routing[version].provider"
                                    :disabled="routingSaving"
                                    class="provider-input"
                                    @change="changeRouteProvider(version)"
                                >
                                    <option value="">Chưa gán nguồn · dừng tra cứu</option>
                                    <option
                                        v-for="provider in providers"
                                        :key="provider.name"
                                        :value="provider.name"
                                        :disabled="provider.status !== 'configured'"
                                    >
                                        {{ provider.label
                                        }}{{ provider.label !== driverLabel(provider.driver) ? ` · ${driverLabel(provider.driver)}` : ''
                                        }}{{ provider.status !== 'configured' ? ' (thiếu cấu hình)' : '' }}
                                    </option>
                                </select>
                                <p v-if="routingErrors[`${version}.provider`]" class="provider-error">
                                    {{ routingErrors[`${version}.provider`][0] }}
                                </p>
                            </div>
                            <div>
                                <label :for="`route-version-${version}`" class="provider-label">Phiên bản API của nhà cung cấp</label
                                ><select
                                    :id="`route-version-${version}`"
                                    v-model="routing[version].api_version"
                                    :disabled="!routing[version].provider || routingSaving"
                                    class="provider-input"
                                >
                                    <option
                                        v-for="endpoint in providerFor(version)?.supported_versions ?? ['v1', 'v2']"
                                        :key="endpoint"
                                        :value="endpoint"
                                    >
                                        Search {{ endpoint }}
                                    </option>
                                </select>
                                <p v-if="routingErrors[`${version}.api_version`]" class="provider-error">
                                    {{ routingErrors[`${version}.api_version`][0] }}
                                </p>
                            </div>
                            <p
                                class="min-h-12 rounded-lg px-3 py-2.5 text-xs leading-5"
                                :class="!routing[version].provider ? 'bg-amber-50 text-amber-800' : 'bg-slate-50 text-slate-500'"
                            >
                                {{
                                    !routing[version].provider
                                        ? 'API này sẽ dừng tra cứu cho đến khi được gán nguồn.'
                                        : routing[version].api_version === 'v2'
                                          ? 'Nếu Search v2 lỗi, hệ thống thử Search v1 với cùng tài khoản.'
                                          : 'Gửi trực tiếp đến Search v1 của tài khoản đã chọn.'
                                }}
                            </p>
                        </div>
                    </div>
                    <div
                        class="flex flex-col gap-3 border-t border-slate-100 bg-slate-50/70 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6"
                    >
                        <p class="text-xs leading-5" :class="routingError ? 'text-rose-600' : 'text-slate-500'">
                            {{
                                routingError ||
                                (routingDirty
                                    ? 'Lưu hoặc huỷ phân luồng trước khi quản lý tài khoản.'
                                    : 'Thay đổi chỉ có hiệu lực sau khi lưu phân luồng.')
                            }}
                        </p>
                        <div class="flex shrink-0 justify-end gap-2">
                            <button
                                v-if="routingDirty"
                                type="button"
                                :disabled="routingSaving"
                                class="provider-button border border-slate-200 bg-white"
                                @click="resetRouting"
                            >
                                Huỷ thay đổi</button
                            ><button
                                type="submit"
                                :disabled="!routingDirty || routingSaving || loading"
                                class="provider-button bg-indigo-600 text-white hover:bg-indigo-700"
                            >
                                <RefreshCw v-if="routingSaving" class="h-4 w-4 animate-spin" /><Check v-else class="h-4 w-4" />{{
                                    routingSaving ? 'Đang lưu...' : 'Lưu phân luồng'
                                }}
                            </button>
                        </div>
                    </div>
                </form>
            </section>

            <section aria-labelledby="accounts-heading" class="provider-panel overflow-hidden">
                <div class="flex flex-col gap-4 border-b border-slate-100 p-5 sm:px-6 xl:flex-row xl:items-center xl:justify-between">
                    <div>
                        <h2 id="accounts-heading" class="font-semibold">
                            Tài khoản nguồn <span class="ml-1 text-sm font-normal text-slate-400">{{ providers.length }}</span>
                        </h2>
                        <p class="mt-1 text-sm text-slate-500">
                            {{
                                attentionCount
                                    ? `${attentionCount} tài khoản cần kiểm tra cấu hình hoặc kết nối.`
                                    : 'Theo dõi kết nối, số dư và hiệu suất từng tài khoản.'
                            }}
                        </p>
                    </div>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <div class="relative">
                            <Search class="pointer-events-none absolute left-3 top-3 h-4 w-4 text-slate-400" /><input
                                v-model="search"
                                type="search"
                                aria-label="Tìm tài khoản nguồn"
                                placeholder="Tìm tên, mã, nhà cung cấp"
                                class="provider-input pl-9 sm:w-60"
                            />
                        </div>
                        <select v-model="filter" aria-label="Lọc tài khoản nguồn" class="provider-input sm:w-auto">
                            <option value="all">Tất cả tài khoản</option>
                            <option value="assigned">Đang phục vụ API</option>
                            <option value="attention">Cần kiểm tra</option>
                        </select>
                    </div>
                </div>
                <div class="provider-row hidden border-b border-slate-100 bg-slate-50/70 py-3 text-xs font-semibold text-slate-500 xl:grid">
                    <span>Tài khoản / Nhà cung cấp</span><span>Phục vụ API</span><span>Số dư nguồn</span><span>Hiệu suất hôm nay</span
                    ><span class="text-right">Thao tác</span>
                </div>
                <ul class="divide-y divide-slate-100">
                    <li v-for="provider in filteredProviders" :key="provider.name" class="provider-row grid py-5 hover:bg-slate-50/50">
                        <div class="flex items-start gap-3">
                            <span
                                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-slate-200 bg-white text-xs font-bold text-slate-600"
                                >{{ provider.driver === 'traloixe' ? 'TL' : 'XP' }}</span
                            >
                            <div class="min-w-0">
                                <p class="break-words text-sm font-semibold">{{ provider.label }}</p>
                                <p class="mt-1 text-xs text-slate-500">{{ driverLabel(provider.driver) }}</p>
                                <p
                                    class="mt-1.5 flex items-center gap-1 text-xs"
                                    :class="provider.status === 'configured' ? 'text-emerald-700' : 'text-amber-700'"
                                >
                                    <CheckCircle2 v-if="provider.status === 'configured'" class="h-3 w-3" /><KeyRound v-else class="h-3 w-3" />{{
                                        provider.status === 'configured' ? 'Đã cấu hình' : 'Cần cấu hình API key'
                                    }}
                                </p>
                            </div>
                        </div>
                        <div>
                            <p class="mb-1.5 text-xs text-slate-400 xl:hidden">Phục vụ API</p>
                            <div v-if="provider.assigned_versions.length" class="flex flex-wrap gap-1.5">
                                <span
                                    v-for="version in provider.assigned_versions"
                                    :key="version"
                                    class="rounded-md border border-indigo-100 bg-indigo-50 px-2 py-1 text-xs font-semibold uppercase text-indigo-700"
                                    >API {{ version }}</span
                                >
                            </div>
                            <span v-else class="text-xs text-slate-400">Chưa gán</span>
                        </div>
                        <div>
                            <p class="mb-1.5 text-xs text-slate-400 xl:hidden">Số dư nguồn</p>
                            <div class="flex items-center gap-1.5">
                                <span v-if="provider.status !== 'configured'" class="text-xs text-slate-400">Chưa kết nối</span
                                ><span v-else-if="provider.balance_loading" class="text-xs text-slate-500">Đang kiểm tra...</span
                                ><span v-else-if="provider.balance_error" class="text-xs font-medium text-rose-600">Không lấy được số dư</span
                                ><span v-else class="text-sm font-semibold tabular-nums">{{ formatBalance(provider.balance) }}</span
                                ><button
                                    v-if="provider.status === 'configured'"
                                    type="button"
                                    :disabled="provider.balance_loading"
                                    class="rounded-md p-2 text-slate-400 hover:bg-slate-100 hover:text-indigo-600 disabled:opacity-40"
                                    :aria-label="`Kiểm tra số dư ${provider.label}`"
                                    title="Kiểm tra kết nối và số dư"
                                    @click="loadBalance(provider, true)"
                                >
                                    <RefreshCw class="h-3.5 w-3.5" :class="{ 'animate-spin': provider.balance_loading }" />
                                </button>
                            </div>
                            <p
                                v-if="provider.balance_checked_at"
                                class="mt-1 text-xs text-slate-400"
                                :title="formatTime(provider.balance_checked_at)"
                            >
                                Kiểm tra
                                {{ new Date(provider.balance_checked_at).toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' }) }}
                            </p>
                            <p v-if="provider.balance_error" class="mt-1 max-w-xs text-xs leading-5 text-rose-600">{{ provider.balance_error }}</p>
                        </div>
                        <div>
                            <p class="mb-1.5 text-xs text-slate-400 xl:hidden">Hiệu suất hôm nay</p>
                            <p class="text-sm tabular-nums">
                                <span class="font-semibold">{{ formatNumber(metricsFor(provider.name)?.requests ?? 0) }}</span
                                ><span class="text-xs text-slate-500"> lượt · </span
                                ><span class="text-xs" :class="metricsFor(provider.name)?.errors ? 'font-semibold text-rose-600' : 'text-slate-500'"
                                    >{{ metricsFor(provider.name)?.errors ?? 0 }} lỗi</span
                                >
                            </p>
                            <p class="mt-1 flex items-center gap-1 text-xs text-slate-400">
                                <Clock3 class="h-3 w-3" />{{
                                    metricsFor(provider.name)?.latency_ms != null
                                        ? `${metricsFor(provider.name)?.latency_ms} ms trung bình`
                                        : 'Chưa có thời gian phản hồi'
                                }}
                            </p>
                            <p v-if="provider.last_error" class="mt-1 text-xs text-slate-400">Lỗi gần nhất: {{ formatTime(provider.last_error) }}</p>
                        </div>
                        <div class="flex gap-1 sm:col-span-2 xl:col-span-1 xl:justify-end">
                            <button
                                type="button"
                                :disabled="routingDirty || routingSaving"
                                class="provider-button border border-slate-200 bg-white px-3 text-xs hover:text-indigo-600"
                                :aria-label="`Sửa ${provider.label}`"
                                @click="openEditModal(provider)"
                            >
                                <Pencil class="h-3.5 w-3.5" /> Sửa</button
                            ><button
                                v-if="provider.deletable"
                                type="button"
                                :disabled="!!provider.assigned_versions.length || routingDirty || routingSaving"
                                :title="provider.assigned_versions.length ? 'Đổi phân luồng trước khi xoá tài khoản' : 'Xoá tài khoản'"
                                :aria-label="`Xoá ${provider.label}`"
                                class="min-h-11 rounded-lg px-2.5 text-slate-400 hover:bg-rose-50 hover:text-rose-600 disabled:cursor-not-allowed disabled:opacity-30"
                                @click="deleteProvider(provider)"
                            >
                                <Trash2 class="h-4 w-4" />
                            </button>
                        </div>
                    </li>
                </ul>
                <div v-if="!filteredProviders.length" class="grid justify-items-center gap-2 px-6 py-12 text-center">
                    <Search class="mb-1 h-7 w-7 text-slate-300" />
                    <p class="text-sm font-semibold">Không tìm thấy tài khoản phù hợp</p>
                    <button
                        type="button"
                        class="mt-2 text-sm font-semibold text-indigo-600"
                        @click="
                            search = '';
                            filter = 'all';
                        "
                    >
                        Xoá bộ lọc
                    </button>
                </div>
                <div class="flex flex-wrap justify-between gap-2 border-t border-slate-100 px-5 py-3 text-xs text-slate-400 sm:px-6">
                    <span
                        >{{ filteredProviders.length }} / {{ providers.length }} tài khoản · Hôm nay
                        {{ new Date(overview.operations.to).toLocaleDateString('vi-VN') }}</span
                    ><span>Thống kê theo lượt tra cứu, không tính riêng mỗi lần thử lại.</span>
                </div>
            </section>
        </template>

        <Modal v-model="showEditorModal" panel-class="max-w-xl">
            <template #header
                ><div class="border-b border-slate-100 px-6 py-5 pr-16">
                    <p class="mb-1 text-xs font-semibold uppercase tracking-wider text-indigo-600">Kết nối nhà cung cấp</p>
                    <h2 class="text-xl font-semibold">{{ editingProvider ? 'Cấu hình tài khoản' : 'Thêm tài khoản nguồn' }}</h2>
                    <p class="mt-1 text-sm font-normal text-slate-500">
                        {{ editingProvider ? 'Để trống API key nếu muốn giữ key hiện tại.' : 'Chọn nhà cung cấp và nhập API key để kết nối.' }}
                    </p>
                </div></template
            >
            <form id="provider-editor-form" class="grid gap-5 p-6" @submit.prevent="saveProvider">
                <div v-if="formError" role="alert" class="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
                    {{ formError }}
                </div>
                <div>
                    <label for="provider-driver" class="provider-label">Nhà cung cấp</label
                    ><select
                        id="provider-driver"
                        v-model="form.driver"
                        :disabled="!!editingProvider || saving"
                        class="provider-input"
                        @change="changeDriver"
                    >
                        <option v-for="driver in driverOptions" :key="driver.name" :value="driver.name">{{ driver.label }}</option>
                    </select>
                    <p v-if="fieldError('driver')" class="provider-error">{{ fieldError('driver') }}</p>
                </div>
                <div>
                    <label for="provider-label" class="provider-label">Tên tài khoản <span class="text-rose-500">*</span></label
                    ><input
                        id="provider-label"
                        v-model="form.label"
                        required
                        maxlength="120"
                        :disabled="(!!editingProvider && !editingProvider.deletable) || saving"
                        placeholder="Ví dụ: Traloixe chính, Traloixe dự phòng"
                        class="provider-input"
                        :aria-invalid="!!fieldError('label')"
                        @input="generateCode"
                    />
                    <p v-if="fieldError('label')" class="provider-error">{{ fieldError('label') }}</p>
                </div>
                <div>
                    <label for="provider-token" class="provider-label"
                        >API key <span v-if="!editingProvider?.credential_configured" class="text-rose-500">*</span></label
                    ><input
                        id="provider-token"
                        v-model="form.token"
                        type="password"
                        autocomplete="new-password"
                        :required="!editingProvider?.credential_configured"
                        :disabled="saving"
                        :placeholder="
                            editingProvider?.credential_configured ? 'Đã lưu API key · nhập key mới để thay thế' : 'Dán API key của nhà cung cấp'
                        "
                        class="provider-input font-mono"
                        :aria-invalid="!!fieldError('token')"
                    />
                    <p v-if="fieldError('token')" class="provider-error">{{ fieldError('token') }}</p>
                    <p class="mt-2 flex items-center gap-1.5 text-xs text-slate-500">
                        <ShieldCheck class="h-3.5 w-3.5" /> API key được mã hoá và không hiển thị lại.
                    </p>
                </div>
                <div class="rounded-lg border border-slate-100 bg-slate-50 p-3.5">
                    <p class="mb-1.5 text-xs font-semibold text-slate-500">Endpoint mặc định</p>
                    <p class="break-all font-mono text-xs leading-5 text-slate-600">
                        {{ driverOptions.find((driver) => driver.name === form.driver)?.url }}
                    </p>
                    <p class="mt-2 text-xs text-slate-400">Tự thiết lập theo nhà cung cấp bạn chọn.</p>
                </div>
                <div class="border-t border-slate-100 pt-4">
                    <button
                        type="button"
                        :aria-expanded="showAdvanced"
                        class="flex w-full items-center justify-between text-sm font-medium text-slate-600"
                        @click="showAdvanced = !showAdvanced"
                    >
                        Cấu hình nâng cao <ChevronDown class="h-4 w-4 transition-transform" :class="{ 'rotate-180': showAdvanced }" />
                    </button>
                    <div v-if="showAdvanced" class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label for="provider-code" class="provider-label">Mã tài khoản</label
                            ><input
                                id="provider-code"
                                v-model="form.code"
                                required
                                maxlength="64"
                                pattern="[a-z0-9][a-z0-9_-]*"
                                :disabled="!!editingProvider || saving"
                                class="provider-input font-mono"
                            />
                            <p v-if="fieldError('code')" class="provider-error">{{ fieldError('code') }}</p>
                        </div>
                        <div class="sm:col-span-2">
                            <label for="provider-url" class="provider-label">Endpoint Search v1</label
                            ><input
                                id="provider-url"
                                v-model="form.url"
                                type="url"
                                :disabled="saving"
                                :placeholder="editingProvider ? 'Để trống để giữ endpoint hiện tại' : ''"
                                class="provider-input font-mono text-xs"
                            />
                            <p v-if="fieldError('url')" class="provider-error">{{ fieldError('url') }}</p>
                        </div>
                        <div v-for="setting in advancedSettings" :key="setting.key">
                            <label :for="`provider-${setting.key}`" class="provider-label">{{ setting.label }}</label
                            ><input
                                :id="`provider-${setting.key}`"
                                v-model.number="form[setting.key]"
                                type="number"
                                :min="setting.min"
                                :max="setting.max"
                                required
                                :disabled="saving"
                                class="provider-input"
                            />
                            <p v-if="fieldError(setting.key)" class="provider-error">{{ fieldError(setting.key) }}</p>
                        </div>
                    </div>
                </div>
                <p v-if="!editingProvider" class="text-xs leading-5 text-slate-500">
                    Sau khi thêm, gán tài khoản cho API v1 hoặc v2 trong phần Phân luồng API.
                </p>
            </form>
            <template #footer
                ><div class="flex w-full justify-end gap-2 border-t border-slate-100 bg-slate-50 px-6 py-4">
                    <button
                        type="button"
                        :disabled="saving"
                        class="provider-button border border-slate-200 bg-white"
                        @click="showEditorModal = false"
                    >
                        Huỷ</button
                    ><button
                        form="provider-editor-form"
                        type="submit"
                        :disabled="saving"
                        class="provider-button bg-indigo-600 text-white hover:bg-indigo-700"
                    >
                        <RefreshCw v-if="saving" class="h-4 w-4 animate-spin" />{{
                            saving ? 'Đang lưu...' : editingProvider ? 'Lưu cấu hình' : 'Thêm tài khoản'
                        }}
                    </button>
                </div></template
            >
        </Modal>
    </div>
</template>

<style scoped>
.provider-panel {
    @apply rounded-xl border border-slate-200 bg-white;
}
.provider-button {
    @apply inline-flex min-h-11 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 disabled:cursor-not-allowed disabled:opacity-40;
}
.provider-label {
    @apply mb-1.5 block text-sm font-medium;
}
.provider-input {
    @apply min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:bg-slate-50 disabled:text-slate-400;
}
.provider-error {
    @apply mt-1.5 text-xs text-rose-600;
}
.provider-input[type='search'] {
    @apply pl-9;
}
.provider-row {
    @apply gap-4 px-5 sm:grid-cols-2 sm:px-6 xl:grid-cols-[minmax(180px,1.6fr)_minmax(110px,0.8fr)_minmax(140px,1fr)_minmax(160px,1.2fr)_110px] xl:items-center;
}
</style>
