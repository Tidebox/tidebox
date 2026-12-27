<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    destroy as revokeInvite,
    renew as renewInvite,
} from '@/actions/App/Http/Controllers/Settings/UserInvitesController';
import {
    disable as disableAccount,
    enable as enableAccount,
    passwordLink,
    status as deletionStatus,
    updateRole,
} from '@/actions/App/Http/Controllers/Settings/UsersController';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import ConfirmDialog from '@/components/ui/alert-dialog/ConfirmDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import AccountLinkDialog from '@/components/users/AccountLinkDialog.vue';
import DeleteAccountDialog from '@/components/users/DeleteAccountDialog.vue';
import InviteDialog from '@/components/users/InviteDialog.vue';
import QuotaDialog from '@/components/users/QuotaDialog.vue';
import SendLinkCheckbox from '@/components/users/SendLinkCheckbox.vue';
import { formatBytes, formatDateTime } from '@/composables/useFormat';
import type {
    CreatedAccountLink,
    UserAccount,
    UserInvite,
    UsersSummary,
} from '@/types/users';

/**
 * Settings > Users (admins only): every account with its role, state and
 * space, the invites nobody used yet, and the actions of an admin. The
 * rules (the last active admin, deleting only a disabled account) are the
 * server's; the menu only leaves out what cannot apply.
 */
const props = defineProps<{
    accounts: UserAccount[];
    invites: UserInvite[];
    summary: UsersSummary;
    quotaMaxGb: number;
    inviteDays: number;
    resetHours: number;
    /** A mailbox is connected: links can be sent from here. */
    canEmail: boolean;
}>();

const { t } = useI18n();
const page = usePage();

const RELOAD = ['accounts', 'invites', 'summary'];
const PAGE = 'settings/Users';

// ── Summary ─────────────────────────────────────────────────────────────

const allocationPercent = computed(() =>
    props.summary.allocation > 0
        ? Math.min(100, (props.summary.used / props.summary.allocation) * 100)
        : 0,
);

const pendingInvites = computed(
    () => props.invites.filter((invite) => !invite.expired).length,
);

// ── Rows ────────────────────────────────────────────────────────────────

function percentOf(account: UserAccount): number {
    return account.quota
        ? Math.min(100, (account.used / account.quota) * 100)
        : 0;
}

function usageText(account: UserAccount): string {
    return account.quota
        ? t('users.usage.ofQuota', {
              used: formatBytes(account.used),
              quota: formatBytes(account.quota),
          })
        : t('users.usage.noLimit', { used: formatBytes(account.used) });
}

function quotaText(quota: number | null): string {
    return quota ? formatBytes(quota) : t('users.quota.none');
}

const statusVariant = {
    active: 'success',
    disabled: 'outline',
    deleting: 'destructive',
} as const;

// ── Simple actions ──────────────────────────────────────────────────────

const working = ref<string | null>(null);

function run(key: string, action: () => void): void {
    if (working.value !== null) {
        return;
    }

    working.value = key;
    action();
}

const visitOptions = {
    preserveScroll: true,
    onFinish: () => {
        working.value = null;
    },
};

function setRole(account: UserAccount, admin: boolean): void {
    run(`role-${account.id}`, () =>
        router.put(
            updateRole.url(account.id),
            { is_admin: admin },
            visitOptions,
        ),
    );
}

function enable(account: UserAccount): void {
    run(`enable-${account.id}`, () =>
        router.post(enableAccount.url(account.id), {}, visitOptions),
    );
}

// ── Confirmed actions ───────────────────────────────────────────────────

const disableTarget = ref<UserAccount | null>(null);
const disabling = ref(false);

function confirmDisable(): void {
    const account = disableTarget.value;

    if (!account || disabling.value) {
        return;
    }

    disabling.value = true;
    router.post(
        disableAccount.url(account.id),
        {},
        {
            preserveScroll: true,
            onFinish: () => {
                disabling.value = false;
                disableTarget.value = null;
            },
        },
    );
}

const deleteTarget = ref<UserAccount | null>(null);
const deleteOpen = computed({
    get: () => deleteTarget.value !== null,
    set: (open: boolean) => {
        if (!open) {
            deleteTarget.value = null;
        }
    },
});

// A password reset link: asked first, with the option to sign out the
// account's phones and app passwords too (off unless ticked).
const resetTarget = ref<UserAccount | null>(null);
const resetSignOut = ref(false);
const resetSend = ref(false);
const resetBusy = ref(false);

function askPasswordLink(account: UserAccount): void {
    resetSignOut.value = false;
    resetSend.value = props.canEmail;
    resetTarget.value = account;
}

function confirmPasswordLink(): void {
    const account = resetTarget.value;

    if (!account || resetBusy.value) {
        return;
    }

    resetBusy.value = true;
    router.post(
        passwordLink.url(account.id),
        { sign_out_devices: resetSignOut.value, send: resetSend.value },
        {
            preserveScroll: true,
            onFinish: () => {
                resetBusy.value = false;
                resetTarget.value = null;
            },
        },
    );
}

const quotaTarget = ref<UserAccount | null>(null);
const quotaOpen = ref(false);

function editQuota(account: UserAccount): void {
    quotaTarget.value = account;
    quotaOpen.value = true;
}

type InviteAction = { invite: UserInvite; kind: 'renew' | 'revoke' };

const inviteAction = ref<InviteAction | null>(null);
const inviteBusy = ref(false);
const inviteSend = ref(false);

watch(inviteAction, (action) => {
    if (action) {
        inviteSend.value = props.canEmail && action.invite.email !== null;
    }
});

function confirmInviteAction(): void {
    const action = inviteAction.value;

    if (!action || inviteBusy.value) {
        return;
    }

    inviteBusy.value = true;
    const options = {
        preserveScroll: true,
        onFinish: () => {
            inviteBusy.value = false;
            inviteAction.value = null;
        },
    };

    if (action.kind === 'renew') {
        router.post(
            renewInvite.url(action.invite.id),
            { send: inviteSend.value },
            options,
        );
    } else {
        router.delete(revokeInvite.url(action.invite.id), options);
    }
}

// ── Invite, and the link shown once ─────────────────────────────────────

const inviteOpen = ref(false);

const created = ref<CreatedAccountLink | null>(null);
const createdOpen = ref(false);
let presentedUrl: string | null = null;

function readCreated(flash: unknown): CreatedAccountLink | null {
    if (typeof flash !== 'object' || flash === null) {
        return null;
    }

    const data = (flash as Record<string, unknown>).accountLink;

    if (typeof data !== 'object' || data === null) {
        return null;
    }

    const link = data as Partial<CreatedAccountLink>;

    if (typeof link.url !== 'string' || typeof link.expires_at !== 'string') {
        return null;
    }

    return {
        kind: link.kind === 'password_reset' ? 'password_reset' : 'invite',
        url: link.url,
        expires_at: link.expires_at,
        name: typeof link.name === 'string' ? link.name : null,
        email: typeof link.email === 'string' ? link.email : null,
        devices_signed_out: link.devices_signed_out === true,
        mail: link.mail === 'sent' || link.mail === 'failed' ? link.mail : null,
    };
}

watch(
    () => page.flash,
    (flash) => {
        const link = readCreated(flash);

        if (link && link.url !== presentedUrl) {
            presentedUrl = link.url;
            created.value = link;
            createdOpen.value = true;
        }
    },
    { immediate: true },
);

let forgetTimer: ReturnType<typeof setTimeout> | undefined;

watch(createdOpen, (open) => {
    clearTimeout(forgetTimer);

    if (open) {
        return;
    }

    // Forget the link: from the page object when it is the only flashed
    // value, and from this page once the dialog has finished closing.
    const flash = page.flash as Record<string, unknown> | undefined;

    if (flash && 'accountLink' in flash && Object.keys(flash).length === 1) {
        router.flash(() => ({}));
    }

    forgetTimer = setTimeout(() => {
        if (!createdOpen.value) {
            created.value = null;
        }
    }, 400);
});

// ── A deletion runs in the queue: look again until it is done ───────────

// A small JSON status (no password confirmation) is polled; the page
// itself is reloaded only once a deletion has finished.
const deletingIds = computed(() =>
    props.accounts
        .filter((account) => account.status === 'deleting')
        .map((account) => account.id),
);

let pollTimer: ReturnType<typeof setInterval> | undefined;
let polling = false;

async function pollDeletions(): Promise<void> {
    if (polling || page.component !== PAGE) {
        return;
    }

    polling = true;

    try {
        const response = await axios.get<{ deleting: number[] }>(
            deletionStatus.url(),
        );
        const still = new Set(response.data.deleting);

        if (deletingIds.value.some((id) => !still.has(id))) {
            router.reload({ only: RELOAD });
        }
    } catch {
        // A network hiccup: the next round tries again.
    } finally {
        polling = false;
    }
}

watch(
    () => deletingIds.value.length > 0,
    (deleting) => {
        clearInterval(pollTimer);
        pollTimer = undefined;

        if (deleting) {
            pollTimer = setInterval(() => void pollDeletions(), 5000);
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    clearTimeout(forgetTimer);
    clearInterval(pollTimer);
});
</script>

<template>
    <Head :title="t('users.title')" />

    <SettingsHeader
        :title="t('users.title')"
        :description="t('users.description')"
    />

    <!-- Summary: accounts and the allocation everybody shares -->
    <section
        class="grid gap-4 rounded-3xl bg-surface-container-low p-4 sm:p-5"
        data-users-summary
    >
        <div class="flex flex-wrap items-center gap-2">
            <span
                class="rounded-full bg-primary-container px-3 py-1 type-label-large text-on-primary-container tabular-nums"
            >
                {{
                    t(
                        'users.summary.accounts',
                        { n: summary.accounts },
                        summary.accounts,
                    )
                }}
            </span>
            <span
                class="rounded-full bg-surface-container-high px-3 py-1 type-label-large text-on-surface-variant tabular-nums"
            >
                {{ t('users.summary.active', { n: summary.active }) }}
            </span>
            <span
                v-if="pendingInvites > 0"
                class="rounded-full bg-surface-container-high px-3 py-1 type-label-large text-on-surface-variant tabular-nums"
            >
                {{
                    t(
                        'users.summary.invites',
                        { n: pendingInvites },
                        pendingInvites,
                    )
                }}
            </span>
            <Button
                class="ms-auto"
                data-user-invite-open
                @click="inviteOpen = true"
            >
                <Icon name="person_add" :size="18" />
                {{ t('users.invite.button') }}
            </Button>
        </div>

        <div class="grid gap-2">
            <p class="type-body-medium text-on-surface">
                {{
                    summary.allocation > 0
                        ? t('users.summary.allocation', {
                              used: formatBytes(summary.used),
                              total: formatBytes(summary.allocation),
                          })
                        : t('users.summary.noAllocation', {
                              used: formatBytes(summary.used),
                          })
                }}
            </p>
            <div
                v-if="summary.allocation > 0"
                class="h-2 overflow-hidden rounded-full bg-surface-container-highest"
                role="progressbar"
                :aria-label="t('users.summary.allocationLabel')"
                aria-valuemin="0"
                aria-valuemax="100"
                :aria-valuenow="Math.round(allocationPercent)"
            >
                <div
                    class="h-full rounded-full transition-[width]"
                    :class="allocationPercent >= 90 ? 'bg-error' : 'bg-primary'"
                    :style="{ width: `${allocationPercent}%` }"
                ></div>
            </div>
        </div>
    </section>

    <!-- Accounts -->
    <SettingsSection :title="t('users.list.title')">
        <div
            v-for="account in accounts"
            :key="account.id"
            class="flex items-start gap-4 px-5 py-4"
            data-settings-row
            :data-user-row="account.id"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-full type-title-medium"
                :class="
                    account.status === 'active'
                        ? 'bg-secondary-container text-on-secondary-container'
                        : 'bg-surface-container-highest text-on-surface-variant'
                "
                aria-hidden="true"
                >{{ account.initial }}</span
            >

            <!-- Name and usage wrap under each other on a phone; the menu
                 stays at the top right, next to the name. -->
            <div
                class="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-3"
            >
                <div class="grid min-w-0 flex-1 basis-48 gap-0.5">
                    <div class="flex min-w-0 items-center gap-2">
                        <span
                            class="truncate type-body-large text-on-surface"
                            >{{ account.name }}</span
                        >
                        <Badge v-if="account.is_self" variant="outline">{{
                            t('users.you')
                        }}</Badge>
                    </div>
                    <span
                        class="truncate type-body-medium text-on-surface-variant"
                        >{{ account.email }}</span
                    >
                    <div class="mt-1 flex flex-wrap gap-1.5">
                        <Badge
                            :variant="account.is_admin ? 'info' : 'secondary'"
                        >
                            {{
                                account.is_admin
                                    ? t('users.role.admin')
                                    : t('users.role.member')
                            }}
                        </Badge>
                        <Badge :variant="statusVariant[account.status]">
                            <Spinner
                                v-if="account.status === 'deleting'"
                                class="size-3.5"
                            />
                            {{ t(`users.status.${account.status}`) }}
                        </Badge>
                    </div>
                </div>

                <div class="grid w-full gap-1.5 sm:w-48">
                    <div
                        v-if="account.quota"
                        class="h-1.5 overflow-hidden rounded-full bg-surface-container-highest"
                        role="progressbar"
                        :aria-label="
                            t('users.usage.barLabel', { name: account.name })
                        "
                        aria-valuemin="0"
                        aria-valuemax="100"
                        :aria-valuenow="Math.round(percentOf(account))"
                    >
                        <div
                            class="h-full rounded-full"
                            :class="
                                percentOf(account) >= 90
                                    ? 'bg-error'
                                    : 'bg-primary'
                            "
                            :style="{ width: `${percentOf(account)}%` }"
                        ></div>
                    </div>
                    <span
                        class="type-body-small text-on-surface-variant tabular-nums"
                        >{{ usageText(account) }}</span
                    >
                </div>
            </div>

            <DropdownMenu v-if="account.status !== 'deleting'">
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="shrink-0"
                        :disabled="working !== null"
                        :title="t('users.menu.more', { name: account.name })"
                        :aria-label="
                            t('users.menu.more', { name: account.name })
                        "
                        :data-user-menu="account.id"
                    >
                        <Spinner
                            v-if="working?.endsWith(`-${account.id}`)"
                            class="size-5"
                        />
                        <Icon v-else name="more_vert" :size="20" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="min-w-64">
                    <DropdownMenuItem
                        @select="setRole(account, !account.is_admin)"
                    >
                        <Icon
                            :name="
                                account.is_admin
                                    ? 'person'
                                    : 'admin_panel_settings'
                            "
                            :size="20"
                        />
                        {{
                            account.is_admin
                                ? t('users.menu.makeMember')
                                : t('users.menu.makeAdmin')
                        }}
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="editQuota(account)">
                        <Icon name="database" :size="20" />
                        {{ t('users.menu.quota') }}
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        v-if="account.status === 'active' && !account.is_self"
                        @select="askPasswordLink(account)"
                    >
                        <Icon name="key" :size="20" />
                        {{ t('users.menu.passwordLink') }}
                    </DropdownMenuItem>
                    <template v-if="!account.is_self">
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-if="account.status === 'disabled'"
                            @select="enable(account)"
                        >
                            <Icon name="person_check" :size="20" />
                            {{ t('users.menu.enable') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-else
                            variant="destructive"
                            @select="disableTarget = account"
                        >
                            <Icon name="person_off" :size="20" />
                            {{ t('users.menu.disable') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            variant="destructive"
                            :disabled="account.status !== 'disabled'"
                            @select="deleteTarget = account"
                        >
                            <Icon name="delete_forever" :size="20" />
                            <span class="grid gap-0.5">
                                <span>{{ t('users.menu.delete') }}</span>
                                <span
                                    v-if="account.status !== 'disabled'"
                                    class="max-w-56 type-body-small whitespace-normal"
                                    >{{
                                        t('users.confirm.deleteOnlyDisabled')
                                    }}</span
                                >
                            </span>
                        </DropdownMenuItem>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    </SettingsSection>

    <!-- Invites nobody used yet -->
    <SettingsSection
        v-if="invites.length"
        :title="t('users.list.invitesTitle')"
        :description="t('users.list.invitesHint')"
    >
        <div
            v-for="invite in invites"
            :key="invite.id"
            class="flex items-start gap-4 px-5 py-4"
            data-settings-row
            :data-user-invite="invite.id"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-full bg-surface-container-highest text-on-surface-variant"
                aria-hidden="true"
            >
                <Icon name="mail" :size="20" />
            </span>

            <div class="grid min-w-0 flex-1 basis-48 gap-0.5">
                <span class="truncate type-body-large text-on-surface">{{
                    invite.name || invite.email || t('users.invite.noEmail')
                }}</span>
                <span
                    v-if="invite.name && invite.email"
                    class="truncate type-body-medium text-on-surface-variant"
                    >{{ invite.email }}</span
                >
                <span class="type-body-small text-on-surface-variant">
                    {{
                        invite.expired
                            ? t('users.invite.expiredOn', {
                                  date: formatDateTime(invite.expires_at),
                              })
                            : t('users.invite.validUntil', {
                                  date: formatDateTime(invite.expires_at),
                              })
                    }}
                    · {{ quotaText(invite.quota) }}
                </span>
                <div class="mt-1 flex flex-wrap gap-1.5">
                    <Badge :variant="invite.is_admin ? 'info' : 'secondary'">
                        {{
                            invite.is_admin
                                ? t('users.role.admin')
                                : t('users.role.member')
                        }}
                    </Badge>
                    <Badge :variant="invite.expired ? 'outline' : 'warning'">
                        {{
                            invite.expired
                                ? t('users.status.expired')
                                : t('users.status.pending')
                        }}
                    </Badge>
                </div>
            </div>

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="shrink-0"
                        :title="
                            t('users.menu.more', {
                                name: invite.name || invite.email || '',
                            })
                        "
                        :aria-label="
                            t('users.menu.more', {
                                name: invite.name || invite.email || '',
                            })
                        "
                    >
                        <Icon name="more_vert" :size="20" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="min-w-56">
                    <DropdownMenuItem
                        @select="inviteAction = { invite, kind: 'renew' }"
                    >
                        <Icon name="link" :size="20" />
                        {{ t('users.menu.copyAgain') }}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant="destructive"
                        @select="inviteAction = { invite, kind: 'revoke' }"
                    >
                        <Icon name="link_off" :size="20" />
                        {{ t('users.menu.revoke') }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    </SettingsSection>

    <InviteDialog
        v-model:open="inviteOpen"
        :quota-max-gb="quotaMaxGb"
        :allocation="summary.allocation"
        :can-email="canEmail"
    />

    <QuotaDialog
        v-model:open="quotaOpen"
        :account="quotaTarget"
        :quota-max-gb="quotaMaxGb"
        :allocation="summary.allocation"
    />

    <ConfirmDialog
        :open="resetTarget !== null"
        icon="key"
        :busy="resetBusy"
        :title="
            t('users.confirm.resetTitle', { name: resetTarget?.name ?? '' })
        "
        :description="
            t('users.confirm.resetText', {
                name: resetTarget?.name ?? '',
                hours: resetHours,
            })
        "
        :confirm-label="
            resetBusy ? t('users.confirm.resetting') : t('users.confirm.reset')
        "
        :confirm-attrs="{ 'data-user-reset-confirm': '' }"
        @update:open="(open) => open || resetBusy || (resetTarget = null)"
        @confirm="confirmPasswordLink"
    >
        <div class="flex items-start gap-3 text-start">
            <Checkbox
                id="user-reset-sign-out"
                class="mt-0.5"
                :model-value="resetSignOut"
                data-user-reset-sign-out
                @update:model-value="(value) => (resetSignOut = value === true)"
            />
            <div class="grid gap-1">
                <Label for="user-reset-sign-out">{{
                    t('users.confirm.resetSignOut')
                }}</Label>
                <p class="type-body-small text-on-surface-variant">
                    {{
                        t('users.confirm.resetSignOutHint', {
                            name: resetTarget?.name ?? '',
                        })
                    }}
                </p>
            </div>
        </div>
        <SendLinkCheckbox
            v-if="canEmail && resetTarget"
            id="user-reset-send"
            v-model="resetSend"
            class="mt-4"
            :address="resetTarget.email"
        />
    </ConfirmDialog>

    <AccountLinkDialog v-model:open="createdOpen" :created="created" />

    <ConfirmDialog
        :open="disableTarget !== null"
        destructive
        icon="person_off"
        :busy="disabling"
        :title="
            t('users.confirm.disableTitle', { name: disableTarget?.name ?? '' })
        "
        :description="
            t('users.confirm.disableText', { name: disableTarget?.name ?? '' })
        "
        :confirm-label="
            disabling
                ? t('users.confirm.disabling')
                : t('users.confirm.disable')
        "
        @update:open="(open) => open || disabling || (disableTarget = null)"
        @confirm="confirmDisable"
    />

    <DeleteAccountDialog v-model:open="deleteOpen" :account="deleteTarget" />

    <ConfirmDialog
        :open="inviteAction !== null"
        :destructive="inviteAction?.kind === 'revoke'"
        :icon="inviteAction?.kind === 'revoke' ? 'link_off' : 'link'"
        :busy="inviteBusy"
        :title="
            inviteAction?.kind === 'revoke'
                ? t('users.confirm.revokeTitle')
                : t('users.confirm.renewTitle')
        "
        :description="
            inviteAction?.kind === 'revoke'
                ? t('users.confirm.revokeText')
                : t('users.confirm.renewText', { days: inviteDays })
        "
        :confirm-label="
            inviteAction?.kind === 'revoke'
                ? t('users.confirm.revoke')
                : t('users.confirm.renew')
        "
        @update:open="(open) => open || inviteBusy || (inviteAction = null)"
        @confirm="confirmInviteAction"
    >
        <SendLinkCheckbox
            v-if="
                canEmail &&
                inviteAction?.kind === 'renew' &&
                inviteAction.invite.email
            "
            id="invite-renew-send"
            v-model="inviteSend"
            :address="inviteAction.invite.email"
        />
    </ConfirmDialog>
</template>
