<?php
/**
 * Dashboard partial — Orders
 * Loaded by page-dashboard.php (?tab=orders)
 *
 * Requires: $user, $base_url from parent template.
 * Fetches GET /bigboss-auth/v1/my-orders on mount and on filter change.
 */

$rest_nonce = wp_create_nonce( 'wp_rest' );
$orders_url = esc_js( rest_url( 'bigboss-auth/v1/my-orders' ) );
?>

<style>
/* Hide scrollbar on the tab strip — touch devices scroll it fine without a visible bar */
.tab-scroll { -webkit-overflow-scrolling: touch; scrollbar-width: none; -ms-overflow-style: none; }
.tab-scroll::-webkit-scrollbar { display: none; }
</style>

<div
    x-data="ordersPage('<?= $orders_url ?>', '<?= esc_js( $rest_nonce ) ?>')"
    x-init="load()"
    class="space-y-5"
>
    <!-- Page heading -->
    <div>
        <h2 class="text-2xl font-bold text-gray-800 dark:text-white">
            <?= __( 'คำสั่งซื้อ', 'jaonaichan' ) ?>
        </h2>
        <p class="text-sm text-gray-500 dark:text-gray-400 mt-0.5">
            <span x-text="pagination.total"></span>
            <?= __( 'รายการ', 'jaonaichan' ) ?>
        </p>
    </div>

    <!-- Status tabs -->
    <div class="tab-scroll flex overflow-x-auto" style="gap:1.25rem;border-bottom:1px solid #e5e7eb;">
        <template x-for="tab in tabs" :key="tab.key">
            <button
                @click="selectTab(tab.key)"
                :class="activeTab === tab.key ? 'font-semibold' : 'font-medium text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200'"
                :style="activeTab === tab.key
                    ? 'color:#D9497A;border-bottom:2px solid #D9497A;margin-bottom:-1px;'
                    : 'border-bottom:2px solid transparent;margin-bottom:-1px;'"
                class="shrink-0 pt-2 pb-3 text-sm transition-colors"
            >
                <span x-text="tab.label"></span>
                <template x-if="bucketCounts[tab.key] > 0">
                    <span x-text="' (' + bucketCounts[tab.key] + ')'"></span>
                </template>
            </button>
        </template>
    </div>

    <!-- Loading skeleton -->
    <template x-if="status === 'loading'">
        <div class="animate-pulse space-y-3">
            <template x-for="i in [1,2,3,4,5]" :key="i">
                <div class="h-20 rounded-2xl bg-gray-200 dark:bg-gray-700"></div>
            </template>
        </div>
    </template>

    <!-- Error state -->
    <template x-if="status === 'error'">
        <div class="rounded-2xl border border-red-200 bg-red-50 dark:bg-red-900/20 dark:border-red-800 p-6 text-center">
            <p class="text-red-600 dark:text-red-400 font-medium" x-text="errorMsg"></p>
            <button @click="load()" class="mt-3 text-sm underline text-red-500 hover:text-red-700">
                <?= __( 'ลองใหม่', 'jaonaichan' ) ?>
            </button>
        </div>
    </template>

    <!-- Order list -->
    <template x-if="status === 'ready'">
        <div class="space-y-3">

            <!-- Empty state -->
            <template x-if="orders.length === 0">
                <div class="rounded-2xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 py-16 text-center">
                    <svg class="mx-auto w-12 h-12 text-gray-300 dark:text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                    </svg>
                    <p class="mt-3 text-sm font-medium text-gray-500 dark:text-gray-400">
                        <?= __( 'ไม่พบคำสั่งซื้อ', 'jaonaichan' ) ?>
                    </p>
                </div>
            </template>

            <!-- Order cards -->
            <template x-for="order in orders" :key="order.id">
                <div class="rounded-2xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 p-4 sm:p-5">

                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">

                        <!-- Left: order info -->
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="text-sm font-bold text-gray-800 dark:text-white" x-text="'คำสั่งซื้อ #' + order.number"></span>
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold"
                                      :style="statusBadge(order.status)"
                                      x-text="(['pending-payment-2','wait-verify-2'].includes(order.status) && order.bill2?.status === 'draft') ? 'อยู่ระหว่างดำเนินการ...' : statusLabel(order.status)">
                                </span>
                                <template x-if="order.bill2?.status && order.bill2.status !== 'draft' && ['pending-payment-2','wait-verify-2'].includes(order.status)">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                                          :style="bill2Badge(order.bill2.status)"
                                          x-text="bill2Label(order.bill2.status)">
                                    </span>
                                </template>
                                <template x-if="order.is_rts">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold" style="background:#d1fae5;color:#065f46;">
                                        ⚡ RTS
                                    </span>
                                </template>
                            </div>

                            <!-- Date + payment -->
                            <p class="text-xs text-gray-400 dark:text-gray-500 mt-1">
                                <span x-text="fmtDate(order.date)"></span>
                                <template x-if="order.payment_method">
                                    <span> · <span x-html="order.payment_method"></span></span>
                                </template>
                            </p>

                            <!-- Products -->
                            <p class="text-sm text-gray-600 dark:text-gray-300 mt-2 leading-snug break-words" x-text="orderProductLine(order)"></p>
                        </div>

                        <!-- Right: total + links — stacked row on mobile, right-aligned column from sm: up -->
                        <div class="flex items-center justify-between gap-3 sm:block flex-shrink-0 mt-1 pt-3 sm:mt-0 sm:pt-0 border-t sm:border-t-0 border-gray-100 dark:border-gray-700 sm:text-right">
                            <div>
                                <p class="text-base font-extrabold text-gray-900 dark:text-white" x-text="fmtMoney(displayAmount(order))"></p>
                                <p class="text-xs text-gray-400 dark:text-gray-500 mt-0.5" x-text="order.item_count + ' รายการ'"></p>
                            </div>
                            <div class="flex items-center gap-4 sm:block">
                                <a
                                    :href="'/thank-you-slave/?wcf-order=' + order.id"
                                    class="inline-flex items-center gap-1 text-xs font-medium hover:underline sm:mt-2"
                                    style="color:#D9497A;"
                                >
                                    <?= __( 'รายละเอียด', 'jaonaichan' ) ?>
                                    <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                                    </svg>
                                </a>
                                <template x-if="canCancel(order)">
                                    <button
                                        @click="cancelOrder(order)"
                                        :disabled="cancelling === order.id"
                                        class="text-xs font-medium text-red-500 hover:underline disabled:opacity-50 sm:mt-2 sm:block sm:w-full sm:text-right"
                                        x-text="cancelling === order.id ? 'กำลังยกเลิก...' : 'ยกเลิกคำสั่งซื้อ'"
                                    ></button>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- Pagination -->
            <template x-if="pagination.total_pages > 1">
                <div class="flex items-center justify-between pt-2">
                    <button
                        @click="load(pagination.page - 1)"
                        :disabled="pagination.page <= 1"
                        class="flex items-center gap-1.5 px-4 py-2 rounded-xl text-sm font-medium text-white disabled:opacity-40 disabled:cursor-not-allowed transition-all duration-200"
                        style="background:linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%); box-shadow: 0 12px 26px -6px rgba(242, 110, 150, .5);"
                        onmouseover="if(!this.disabled){this.style.transform='translateY(-2px)';this.style.boxShadow='0 16px 32px -6px rgba(242, 110, 150, .6)'}"
                        onmouseout="this.style.transform='';this.style.boxShadow='0 12px 26px -6px rgba(242, 110, 150, .5)'"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                        </svg>
                        <?= __( 'ก่อนหน้า', 'jaonaichan' ) ?>
                    </button>

                    <span class="text-sm text-gray-500 dark:text-gray-400">
                        <?= __( 'หน้า', 'jaonaichan' ) ?>
                        <span x-text="pagination.page" class="font-semibold text-gray-800 dark:text-white"></span>
                        /
                        <span x-text="pagination.total_pages"></span>
                    </span>

                    <button
                        @click="load(pagination.page + 1)"
                        :disabled="pagination.page >= pagination.total_pages"
                        class="flex items-center gap-1.5 px-4 py-2 rounded-xl text-sm font-medium text-white disabled:opacity-40 disabled:cursor-not-allowed transition-all duration-200"
                        style="background:linear-gradient(120deg, #F26E96 0%, #FF8FAF 55%, #FFC078 100%); box-shadow: 0 12px 26px -6px rgba(242, 110, 150, .5);"
                        onmouseover="if(!this.disabled){this.style.transform='translateY(-2px)';this.style.boxShadow='0 16px 32px -6px rgba(242, 110, 150, .6)'}"
                        onmouseout="this.style.transform='';this.style.boxShadow='0 12px 26px -6px rgba(242, 110, 150, .5)'"
                    >
                        <?= __( 'ถัดไป', 'jaonaichan' ) ?>
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/>
                        </svg>
                    </button>
                </div>
            </template>

        </div>
    </template>

</div>

<script>
function ordersPage(apiUrl, nonce) {
    return {
        status:       'loading',
        orders:       [],
        pagination:   { page: 1, per_page: 10, total: 0, total_pages: 1 },
        errorMsg:     '',

        // Customer-facing tabs — must match the bucket keys/status lists My_Orders_API::status_buckets() groups server-side
        tabs: [
            { key: 'any',       label: 'ทั้งหมด' },
            { key: 'to_pay',    label: 'ที่ต้องชำระ' },
            { key: 'to_verify', label: 'ที่ต้องจัดส่ง' },
            { key: 'to_ship',   label: 'ที่ต้องได้รับ' },
            { key: 'completed', label: 'สำเร็จ' },
            { key: 'cancelled', label: 'ยกเลิกแล้ว' },
        ],
        bucketStatusMap: {
            to_pay:    'pending,waiting-transfer,pending-payment-1,pending-payment-2',
            to_verify: 'processing,wait-verify-1,wait-verify-2',
            to_ship:   'paid-1,paid-2,packed,wait-tracking,tracked,wait-shipping,shipped',
            completed: 'completed',
            cancelled: 'cancelled,refunded,failed',
        },
        activeTab:    'any',
        filterStatus: 'any',
        bucketCounts: {},
        cancelling:   null,

        async load(page = 1) {
            this.status = 'loading';
            try {
                const params = new URLSearchParams({
                    page,
                    per_page: 10,
                    status:   this.filterStatus,
                });
                const res  = await fetch(`${apiUrl}?${params}`, { headers: { 'X-WP-Nonce': nonce }, cache: 'no-store' });
                const data = await res.json();
                if (!res.ok) throw new Error(data.message || 'โหลดไม่สำเร็จ');
                this.orders       = data.data;
                this.pagination   = data.pagination;
                this.bucketCounts = data.bucket_counts || {};
                this.status       = 'ready';
            } catch (e) {
                this.errorMsg = e.message;
                this.status   = 'error';
            }
        },

        selectTab(key) {
            this.activeTab    = key;
            this.filterStatus = key === 'any' ? 'any' : this.bucketStatusMap[key];
            this.load(1);
        },

        canCancel(order) {
            return order.can_cancel === true;   // decided by the server (my_orders_api.php cancellable_statuses), same rule the cancel endpoint enforces
        },

        async cancelOrder(order) {
            if (!confirm(`ยืนยันยกเลิกคำสั่งซื้อ #${order.number}?`)) return;
            this.cancelling = order.id;
            try {
                const res  = await fetch(`/wp-json/bigboss-auth/v1/my-orders/${order.id}/cancel`, {
                    method:  'PATCH',
                    headers: { 'X-WP-Nonce': nonce },
                });
                const data = await res.json();
                if (!res.ok || !data.success) throw new Error(data.message || 'ยกเลิกไม่สำเร็จ');
                await this.load(this.pagination.page);
            } catch (e) {
                alert(e.message);
            } finally {
                this.cancelling = null;
            }
        },

        fmtMoney(amount) {
            return new Intl.NumberFormat('th-TH', { style: 'currency', currency: 'THB', minimumFractionDigits: 0 }).format(amount);
        },

        fmtDate(str) {
            if (!str) return '-';
            return new Date(str).toLocaleDateString('th-TH', { year: 'numeric', month: 'short', day: 'numeric' });
        },

        statusLabel(s) {
            const m = {
                pending: 'รอดำเนินการ', processing: 'กำลังดำเนินการ', 'on-hold': 'ระงับไว้',
                completed: 'สำเร็จแล้ว', cancelled: 'ยกเลิก', refunded: 'คืนเงิน', failed: 'ล้มเหลว',
                'waiting-transfer': 'รอโอนเงิน',
                'pending-payment-1': 'รอชำระบิล 1', 'pending-payment-2': 'รอชำระบิล 2',
                'wait-verify-1': 'รอตรวจสอบ (1)', 'wait-verify-2': 'รอตรวจสอบ (2)',
                'paid-1': 'ชำระแล้ว (1)', 'paid-2': 'ชำระแล้ว (2)',
                'packed': 'แพ็คแล้ว', 'wait-tracking': 'รอการติดตาม', 'tracked': 'ติดตามแล้ว',
                'wait-shipping': 'รอการจัดส่ง', 'shipped': 'จัดส่งแล้ว',
            };
            return m[s] || s;
        },

        statusBadge(s) {
            const m = {
                pending: 'background:#fef9c3;color:#854d0e',
                processing: 'background:#dbeafe;color:#1e40af',
                'on-hold': 'background:#f3f4f6;color:#374151',
                completed: 'background:#dcfce7;color:#166534',
                cancelled: 'background:#fee2e2;color:#991b1b',
                refunded: 'background:#f3f4f6;color:#374151',
                failed: 'background:#fee2e2;color:#991b1b',
                'waiting-transfer': 'background:#fef3c7;color:#92400e',
                'pending-payment-1': 'background:#fef3c7;color:#92400e',
                'pending-payment-2': 'background:#fed7aa;color:#9a3412',
                'wait-verify-1': 'background:#fef3c7;color:#92400e',
                'wait-verify-2': 'background:#fed7aa;color:#9a3412',
                'paid-1': 'background:#dbeafe;color:#1e40af',
                'paid-2': 'background:#bfdbfe;color:#1d4ed8',
                'packed': 'background:#d1fae5;color:#065f46',
                'wait-tracking': 'background:#fef9c3;color:#854d0e',
                'tracked': 'background:#bfdbfe;color:#1e40af',
                'wait-shipping': 'background:#ddd6fe;color:#5b21b6',
                'shipped': 'background:#6ee7b7;color:#064e3b',
            };
            return m[s] || 'background:#f3f4f6;color:#374151';
        },

        orderProductLine(order) {
            const names = order.product_names.join(', ');
            return order.more_items > 0 ? `${names} +${order.more_items} รายการ` : names;
        },

        bill2Label(s) {
            const m = { draft: 'Draft', pending: 'เปิดแล้ว', submitted: 'ส่งสลิปแล้ว', paid: 'ชำระแล้ว' };
            return m[s] || s;
        },

        bill2Badge(s) {
            const m = {
                draft:     'background:#f3f4f6;color:#6b7280',
                pending:   'background:#fef9c3;color:#854d0e',
                submitted: 'background:#fed7aa;color:#9a3412',
                paid:      'background:#dcfce7;color:#166534',
            };
            return m[s] || 'background:#f3f4f6;color:#6b7280';
        },

        displayAmount(order) {
            const bill1 = ['pending-payment-1', 'wait-verify-1', 'paid-1'];
            const bill2 = ['pending-payment-2', 'wait-verify-2', 'paid-2'];
            if (bill1.includes(order.status)) return order.bill1?.amount > 0 ? order.bill1.amount : order.total;
            if (bill2.includes(order.status)) return order.bill2?.amount > 0 ? order.bill2.amount : order.total;
            return order.total;
        },
    };
}
</script>
