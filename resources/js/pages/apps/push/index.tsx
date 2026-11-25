import { Head } from '@inertiajs/react';
import FeatureUnavailable from '@/components/feature-unavailable';
import { usePlatformFeatures } from '@/hooks/use-platform-features';
import AppLayout from '@/layouts/app-layout';
import { InstallationTable } from '@/push/InstallationTable';
import { PushForm } from '@/push/PushForm';
import type { BreadcrumbItem, Installation, MoziaApp } from '@/types';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    installations: Installation[];
};

export default function PushPage({ app, installations }: Props) {
    const appData = app.data;
    const features = usePlatformFeatures();

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Push', href: `/apps/${appData.id}/push` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Push notifications`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Push notifications"
                    description={`${installations.length} registered ${installations.length === 1 ? 'device' : 'devices'}`}
                />

                {/* Send Push Form -- REL-06: only where the server can deliver */}
                {features.push ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Send a push notification
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <PushForm appId={appData.id} />
                        </CardContent>
                    </Card>
                ) : (
                    <FeatureUnavailable title="Push delivery is not available">
                        Mozia Core 1.0 does not deliver push notifications, and
                        the send API answers 501 PUSH_UNAVAILABLE. Devices still
                        register their installations, listed below.
                    </FeatureUnavailable>
                )}

                {/* Installations */}
                <div>
                    <h2 className="mb-3 text-base font-bold tracking-[-0.01em]">
                        Registered installations
                    </h2>
                    <InstallationTable installations={installations} />
                </div>
            </div>
        </AppLayout>
    );
}
