import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    BarChart3,
    Bell,
    Boxes,
    Bug,
    ChevronDown,
    Cloud,
    Code2,
    Database,
    Eye,
    FileText,
    FunctionSquare,
    Gauge,
    History,
    LayoutGrid,
    Moon,
    Radio,
    Search,
    Settings,
    Shield,
    Sun,
    Terminal,
    Users,
    Webhook,
    Workflow,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { useAppearance } from '@/hooks/use-appearance';
import {
    type PlatformFeatures,
    usePlatformFeatures,
} from '@/hooks/use-platform-features';
import { dashboard } from '@/routes';
import type { NavItem } from '@/types';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarSeparator,
} from '@/ui/sidebar';

type SidebarApp = {
    id: number;
    name: string;
    slug: string;
};

const mainNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        href: dashboard(),
        icon: LayoutGrid,
    },
    {
        title: 'Apps',
        href: '/apps',
        icon: Boxes,
    },
];

type NavGroup = {
    label: string;
    items: NavItem[];
};

function getAppNavGroups(
    appId: number,
    features: PlatformFeatures,
): NavGroup[] {
    const groups: NavGroup[] = [
        {
            label: 'General',
            items: [
                {
                    title: 'Overview',
                    href: `/apps/${appId}`,
                    icon: LayoutGrid,
                },
            ],
        },
        {
            label: 'Data',
            items: [
                {
                    title: 'Collections',
                    href: `/apps/${appId}/collections`,
                    icon: Database,
                },
                {
                    title: 'Files',
                    href: `/apps/${appId}/files`,
                    icon: FileText,
                },
            ],
        },
        {
            label: 'Operate',
            items: [
                {
                    title: 'Monitoring',
                    href: `/apps/${appId}/monitoring`,
                    icon: Gauge,
                },
                {
                    title: 'Realtime',
                    href: `/apps/${appId}/realtime`,
                    icon: Radio,
                },
                {
                    title: 'Push',
                    href: `/apps/${appId}/push`,
                    icon: Bell,
                },
                {
                    title: 'Webhooks',
                    href: `/apps/${appId}/webhooks`,
                    icon: Webhook,
                },
                {
                    title: 'Lifecycle hooks',
                    href: `/apps/${appId}/lifecycle-hooks`,
                    icon: Workflow,
                },
                {
                    title: 'Functions',
                    href: `/apps/${appId}/functions`,
                    icon: FunctionSquare,
                },
                {
                    title: 'Cloud functions',
                    href: `/apps/${appId}/cloud-code/functions`,
                    icon: Cloud,
                },
                {
                    title: 'Cloud hooks',
                    href: `/apps/${appId}/cloud-code/hooks`,
                    icon: Webhook,
                },
            ],
        },
        {
            label: 'Users and access',
            items: [
                {
                    title: 'App users',
                    href: `/apps/${appId}/users`,
                    icon: Users,
                },
                {
                    title: 'Roles',
                    href: `/apps/${appId}/roles`,
                    icon: Shield,
                },
            ],
        },
        {
            label: 'Developer tools',
            items: [
                {
                    title: 'Query playground',
                    href: `/apps/${appId}/devtools/query-playground`,
                    icon: Terminal,
                },
                {
                    title: 'Query analyzer',
                    href: `/apps/${appId}/devtools/query-analyzer`,
                    icon: Search,
                },
                {
                    title: 'Realtime tester',
                    href: `/apps/${appId}/devtools/realtime-tester`,
                    icon: Code2,
                },
                {
                    title: 'Event inspector',
                    href: `/apps/${appId}/devtools/event-inspector`,
                    icon: Activity,
                },
                {
                    title: 'API debugger',
                    href: `/apps/${appId}/devtools/api-debugger`,
                    icon: Bug,
                },
                {
                    title: 'Time travel',
                    href: `/apps/${appId}/devtools/time-travel`,
                    icon: History,
                },
                {
                    title: 'Subscription visualizer',
                    href: `/apps/${appId}/devtools/subscription-visualizer`,
                    icon: Eye,
                },
                {
                    title: 'Event logs',
                    href: `/apps/${appId}/devtools/event-logs`,
                    icon: BarChart3,
                },
            ],
        },
        {
            label: 'Configuration',
            items: [
                {
                    title: 'Analytics',
                    href: `/apps/${appId}/analytics`,
                    icon: BarChart3,
                },
                {
                    title: 'Settings',
                    href: `/apps/${appId}/settings`,
                    icon: Settings,
                },
            ],
        },
    ];

    // REL-06: features this server does not serve are not offered. Their pages still
    // answer (and say why), so existing data stays reachable by URL.
    const unavailable = new Set<string>([
        ...(features.push ? [] : [`/apps/${appId}/push`]),
        ...(features.webhooks ? [] : [`/apps/${appId}/webhooks`]),
        ...(features.lifecycleHooks ? [] : [`/apps/${appId}/lifecycle-hooks`]),
        ...(features.functions ? [] : [`/apps/${appId}/functions`]),
        ...(features.cloudCode
            ? []
            : [
                  `/apps/${appId}/cloud-code/functions`,
                  `/apps/${appId}/cloud-code/hooks`,
              ]),
    ]);

    return groups
        .filter(
            (group) => features.devtools || group.label !== 'Developer tools',
        )
        .map((group) => ({
            ...group,
            items: group.items.filter(
                (item) => !unavailable.has(String(item.href)),
            ),
        }));
}

export function AppSidebar() {
    const { userApps, currentAppId } = usePage<{
        userApps: SidebarApp[];
        currentAppId: number | null;
    }>().props;

    const features = usePlatformFeatures();

    const currentApp = currentAppId
        ? (userApps ?? []).find((a) => a.id === currentAppId)
        : null;

    const { appearance, updateAppearance } = useAppearance();

    const [appSearch, setAppSearch] = useState('');
    const filteredApps = useMemo(() => {
        const apps = userApps ?? [];
        if (!appSearch.trim()) {
            return apps;
        }
        const query = appSearch.toLowerCase();
        return apps.filter(
            (app) =>
                app.name.toLowerCase().includes(query) ||
                app.slug.toLowerCase().includes(query),
        );
    }, [userApps, appSearch]);

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />

                {/* App Selector + App Navigation */}
                {currentApp && (userApps ?? []).length > 0 && (
                    <>
                        <SidebarSeparator />
                        <SidebarGroup className="px-2 py-0">
                            <SidebarGroupLabel>Current app</SidebarGroupLabel>
                            <SidebarMenu>
                                <SidebarMenuItem>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <SidebarMenuButton className="w-full justify-between font-medium">
                                                <span className="flex items-center gap-2 truncate">
                                                    <Boxes className="size-4 shrink-0" />
                                                    <span className="truncate">
                                                        {currentApp.name}
                                                    </span>
                                                </span>
                                                <ChevronDown className="size-4 shrink-0 opacity-50" />
                                            </SidebarMenuButton>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent
                                            className="w-56"
                                            align="start"
                                        >
                                            {(userApps ?? []).length > 5 && (
                                                <div className="px-2 pt-1 pb-1.5">
                                                    <div className="relative">
                                                        <Search className="absolute top-1/2 left-2 size-3.5 -translate-y-1/2 text-muted-foreground" />
                                                        <input
                                                            type="text"
                                                            placeholder="Search apps…"
                                                            value={appSearch}
                                                            onChange={(e) =>
                                                                setAppSearch(
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="h-8 w-full rounded-md border border-input bg-transparent px-2 pl-7 text-sm placeholder:text-muted-foreground focus:ring-1 focus:ring-ring focus:outline-none"
                                                            onClick={(e) =>
                                                                e.stopPropagation()
                                                            }
                                                            onKeyDown={(e) =>
                                                                e.stopPropagation()
                                                            }
                                                        />
                                                    </div>
                                                </div>
                                            )}
                                            <div className="max-h-60 overflow-y-auto">
                                                {filteredApps.length === 0 ? (
                                                    <div className="px-2 py-3 text-center text-sm text-muted-foreground">
                                                        No apps found
                                                    </div>
                                                ) : (
                                                    filteredApps.map((app) => (
                                                        <DropdownMenuItem
                                                            key={app.id}
                                                            asChild
                                                        >
                                                            <Link
                                                                href={`/apps/${app.id}`}
                                                                className="w-full cursor-pointer"
                                                            >
                                                                <Boxes className="mr-2 size-4" />
                                                                <span className="truncate">
                                                                    {app.name}
                                                                </span>
                                                            </Link>
                                                        </DropdownMenuItem>
                                                    ))
                                                )}
                                            </div>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </SidebarMenuItem>
                            </SidebarMenu>
                        </SidebarGroup>

                        {getAppNavGroups(currentApp.id, features).map(
                            (group) => (
                                <NavMain
                                    key={group.label}
                                    items={group.items}
                                    label={group.label}
                                />
                            ),
                        )}
                    </>
                )}
            </SidebarContent>

            <SidebarFooter>
                {/* Dark Mode Toggle */}
                <SidebarGroup className="px-2 py-0 group-data-[collapsible=icon]:hidden">
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                onClick={() =>
                                    updateAppearance(
                                        appearance === 'dark'
                                            ? 'light'
                                            : 'dark',
                                    )
                                }
                                tooltip={{
                                    children:
                                        appearance === 'dark'
                                            ? 'Light mode'
                                            : 'Dark mode',
                                }}
                            >
                                {appearance === 'dark' ? (
                                    <Sun className="size-4" />
                                ) : (
                                    <Moon className="size-4" />
                                )}
                                <span>
                                    {appearance === 'dark'
                                        ? 'Light mode'
                                        : 'Dark mode'}
                                </span>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroup>

                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
