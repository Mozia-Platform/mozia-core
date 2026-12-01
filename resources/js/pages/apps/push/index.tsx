import { Head } from '@inertiajs/react';
import { Bell, Clock, History, Send, Server, Smartphone } from 'lucide-react';
import { useState } from 'react';
import AppLayout from '@/layouts/app-layout';
import { ComposeTab } from '@/push/ComposeTab';
import { HistoryTab, ScheduledTab } from '@/push/HistoryTab';
import { InstallationsTab } from '@/push/InstallationsTab';
import { OverviewTab } from '@/push/OverviewTab';
import { ProvidersTab } from '@/push/ProvidersTab';
import type {
    BreadcrumbItem,
    MoziaApp,
    PushCan,
    PushInstallation,
    PushNotificationSummary,
    PushProviderConfig,
    PushStats,
} from '@/types';
import { SectionHeader } from '@/ui/section-header';

type Tab =
    | 'overview'
    | 'providers'
    | 'installations'
    | 'compose'
    | 'scheduled'
    | 'history';

type Props = {
    app: { data: MoziaApp };
    installations: { data: PushInstallation[] };
    providers: { data: PushProviderConfig[] };
    notifications: PushNotificationSummary[];
    stats: PushStats;
    pushAvailable: boolean;
    can: PushCan;
};

export default function PushPage({
    app,
    installations,
    providers,
    notifications,
    stats,
    pushAvailable,
    can,
}: Props) {
    const appData = app.data;
    const [activeTab, setActiveTab] = useState<Tab>('overview');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Push', href: `/apps/${appData.id}/push` },
    ];

    // Permission-aware navigation: a tab is only offered when its action is allowed server-side.
    const tabs = (
        [
            { key: 'overview', label: 'Overview', icon: Bell, show: true },
            {
                key: 'providers',
                label: 'Providers',
                icon: Server,
                show: can.manageProviders,
            },
            {
                key: 'installations',
                label: 'Devices',
                icon: Smartphone,
                show: can.viewInstallations,
            },
            {
                key: 'compose',
                label: 'Compose',
                icon: Send,
                show: can.sendPush,
            },
            {
                key: 'scheduled',
                label: 'Scheduled',
                icon: Clock,
                show: can.viewPush,
            },
            {
                key: 'history',
                label: 'History',
                icon: History,
                show: can.viewPush,
            },
        ] as { key: Tab; label: string; icon: typeof Send; show: boolean }[]
    ).filter((t) => t.show);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} – Push notifications`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Push notifications"
                    description="Configure providers, send to devices, and track delivery status."
                />

                <div
                    role="tablist"
                    aria-label="Push notification sections"
                    className="flex max-w-full gap-1 overflow-x-auto rounded-lg border bg-muted p-1 sm:w-fit"
                >
                    {tabs.map((tab) => (
                        <button
                            key={tab.key}
                            type="button"
                            role="tab"
                            aria-selected={activeTab === tab.key}
                            onClick={() => setActiveTab(tab.key)}
                            className={`flex shrink-0 items-center gap-2 rounded-md px-3.5 py-2 text-sm font-semibold whitespace-nowrap transition-colors duration-150 ease-out max-sm:min-h-11 ${
                                activeTab === tab.key
                                    ? 'bg-card text-foreground shadow-xs ring-1 ring-border'
                                    : 'text-muted-foreground hover:bg-card/60 hover:text-foreground'
                            }`}
                        >
                            <tab.icon className="size-4" />
                            {tab.label}
                        </button>
                    ))}
                </div>

                {activeTab === 'overview' && (
                    <OverviewTab
                        stats={stats}
                        can={can}
                        pushAvailable={pushAvailable}
                        onConfigure={() =>
                            setActiveTab(
                                can.manageProviders ? 'providers' : 'overview',
                            )
                        }
                        onCompose={() =>
                            setActiveTab(can.sendPush ? 'compose' : 'overview')
                        }
                    />
                )}
                {activeTab === 'providers' && can.manageProviders && (
                    <ProvidersTab
                        appId={appData.id}
                        providers={providers.data}
                        canManage={can.manageProviders}
                    />
                )}
                {activeTab === 'installations' && can.viewInstallations && (
                    <InstallationsTab
                        appId={appData.id}
                        installations={installations.data}
                        canManage={can.manageInstallations}
                    />
                )}
                {activeTab === 'compose' && can.sendPush && (
                    <ComposeTab
                        appId={appData.id}
                        onSent={() => setActiveTab('history')}
                    />
                )}
                {activeTab === 'scheduled' && can.viewPush && (
                    <ScheduledTab
                        appId={appData.id}
                        notifications={notifications}
                        canManage={can.sendPush}
                    />
                )}
                {activeTab === 'history' && can.viewPush && (
                    <HistoryTab
                        appId={appData.id}
                        notifications={notifications}
                        canManage={can.sendPush}
                    />
                )}
            </div>
        </AppLayout>
    );
}
