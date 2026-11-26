import { Head, router, useForm } from '@inertiajs/react';
import { Edit2, Plus, Shield, ShieldCheck, Trash2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import AppLayout from '@/layouts/app-layout';
import type {
    AppRole,
    BreadcrumbItem,
    MoziaApp,
    PermissionGroup,
} from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';
import { Checkbox } from '@/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/ui/dialog';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { Separator } from '@/ui/separator';

function getCsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function slugify(text: string): string {
    return text
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/(^-|-$)/g, '');
}

export default function RolesIndex({
    app,
    roles,
    availablePermissions,
}: {
    app: { data: MoziaApp };
    roles: { data: AppRole[] };
    availablePermissions: PermissionGroup;
}) {
    const appData = app.data;
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [editingRole, setEditingRole] = useState<AppRole | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Roles', href: `/apps/${appData.id}/roles` },
    ];

    function handleDeleteRole(role: AppRole) {
        if (
            !confirm(
                `Delete role "${role.name}"? Users with this role will be set to Viewer.`,
            )
        ) {
            return;
        }

        fetch(`/api/apps/${appData.id}/roles/${role.id}`, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            credentials: 'same-origin',
        })
            .then(() => router.reload())
            .catch(console.error);
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} – Roles`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="text-2xl font-bold">
                            Roles & Permissions
                        </h1>
                        <p className="text-muted-foreground">
                            Manage access roles for {appData.name}
                        </p>
                    </div>
                    <Dialog open={isCreateOpen} onOpenChange={setIsCreateOpen}>
                        <DialogTrigger asChild>
                            <Button>
                                <Plus className="size-4" />
                                Create Role
                            </Button>
                        </DialogTrigger>
                        <DialogContent className="max-h-[80vh] max-w-2xl overflow-y-auto">
                            <DialogHeader>
                                <DialogTitle>Create Custom Role</DialogTitle>
                                <DialogDescription>
                                    Define a new role with specific permissions.
                                </DialogDescription>
                            </DialogHeader>
                            <RoleForm
                                appId={appData.id}
                                availablePermissions={availablePermissions}
                                onComplete={() => {
                                    setIsCreateOpen(false);
                                    router.reload();
                                }}
                            />
                        </DialogContent>
                    </Dialog>
                </div>

                <div className="grid gap-4">
                    {roles.data.map((role) => (
                        <Card key={role.id}>
                            <CardHeader>
                                <div className="flex items-center justify-between">
                                    <div className="flex items-center gap-3">
                                        <div className="flex size-10 items-center justify-center rounded-lg bg-primary/10">
                                            {role.is_system ? (
                                                <ShieldCheck className="size-5 text-primary" />
                                            ) : (
                                                <Shield className="size-5 text-primary" />
                                            )}
                                        </div>
                                        <div>
                                            <CardTitle className="flex items-center gap-2 text-base">
                                                {role.name}
                                                {role.is_system && (
                                                    <Badge variant="secondary">
                                                        System
                                                    </Badge>
                                                )}
                                            </CardTitle>
                                            <CardDescription className="font-mono text-xs">
                                                {role.slug}
                                            </CardDescription>
                                        </div>
                                    </div>
                                    <div className="flex gap-2">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => setEditingRole(role)}
                                        >
                                            <Edit2 className="size-3.5" />
                                            Edit
                                        </Button>
                                        {!role.is_system && (
                                            <Button
                                                variant="destructive"
                                                size="sm"
                                                onClick={() =>
                                                    handleDeleteRole(role)
                                                }
                                            >
                                                <Trash2 className="size-3.5" />
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            </CardHeader>
                            <CardContent>
                                <div className="flex flex-wrap gap-1.5">
                                    {Object.entries(role.permissions)
                                        .filter(([, enabled]) => enabled)
                                        .map(([perm]) => (
                                            <Badge
                                                key={perm}
                                                variant="outline"
                                                className="text-xs"
                                            >
                                                {perm}
                                            </Badge>
                                        ))}
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>

                {/* Edit Dialog */}
                <Dialog
                    open={editingRole !== null}
                    onOpenChange={(open) => {
                        if (!open) setEditingRole(null);
                    }}
                >
                    <DialogContent className="max-h-[80vh] max-w-2xl overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle>
                                Edit Role: {editingRole?.name}
                                {editingRole?.is_system && (
                                    <Badge variant="secondary" className="ml-2">
                                        System
                                    </Badge>
                                )}
                            </DialogTitle>
                            <DialogDescription>
                                {editingRole?.is_system
                                    ? 'You can adjust permissions for system roles.'
                                    : "Update this role's name, slug, and permissions."}
                            </DialogDescription>
                        </DialogHeader>
                        {editingRole && (
                            <RoleForm
                                appId={appData.id}
                                role={editingRole}
                                availablePermissions={availablePermissions}
                                onComplete={() => {
                                    setEditingRole(null);
                                    router.reload();
                                }}
                            />
                        )}
                    </DialogContent>
                </Dialog>
            </div>
        </AppLayout>
    );
}

function RoleForm({
    appId,
    role,
    availablePermissions,
    onComplete,
}: {
    appId: number;
    role?: AppRole;
    availablePermissions: PermissionGroup;
    onComplete: () => void;
}) {
    const isEditing = !!role;
    const isSystem = role?.is_system ?? false;

    const { data, setData, processing } = useForm({
        name: role?.name ?? '',
        slug: role?.slug ?? '',
        permissions: role?.permissions ?? {},
    });

    function handleNameChange(name: string) {
        setData((prev) => ({
            ...prev,
            name,
            ...(!isEditing ? { slug: slugify(name) } : {}),
        }));
    }

    function togglePermission(permission: string) {
        setData('permissions', {
            ...data.permissions,
            [permission]: !data.permissions[permission],
        });
    }

    function toggleCategory(category: string, enabled: boolean) {
        const perms = availablePermissions[category];
        const updated = { ...data.permissions };

        for (const perm of Object.keys(perms)) {
            updated[perm] = enabled;
        }

        setData('permissions', updated);
    }

    function handleSubmit(e: FormEvent) {
        e.preventDefault();

        const url = isEditing
            ? `/api/apps/${appId}/roles/${role.id}`
            : `/api/apps/${appId}/roles`;

        fetch(url, {
            method: isEditing ? 'PUT' : 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            credentials: 'same-origin',
            body: JSON.stringify(data),
        })
            .then((res) => {
                if (!res.ok) throw new Error('Failed');

                return res.json();
            })
            .then(() => onComplete())
            .catch(console.error);
    }

    return (
        <form onSubmit={handleSubmit} className="space-y-6">
            {/* Name and Slug */}
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="space-y-2">
                    <Label htmlFor="role-name">Role Name</Label>
                    <Input
                        id="role-name"
                        value={data.name}
                        onChange={(e) => handleNameChange(e.target.value)}
                        placeholder="Content Manager"
                        required
                        disabled={isSystem}
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="role-slug">Slug</Label>
                    <Input
                        id="role-slug"
                        value={data.slug}
                        onChange={(e) => setData('slug', e.target.value)}
                        placeholder="content-manager"
                        required
                        disabled={isSystem}
                        className="font-mono"
                    />
                </div>
            </div>

            {/* Permission Matrix */}
            <div className="space-y-4">
                <h3 className="text-sm font-semibold">Permissions</h3>
                {Object.entries(availablePermissions).map(
                    ([category, perms]) => {
                        const allEnabled = Object.keys(perms).every(
                            (p) => data.permissions[p],
                        );
                        const someEnabled = Object.keys(perms).some(
                            (p) => data.permissions[p],
                        );

                        return (
                            <div
                                key={category}
                                className="space-y-3 rounded-lg border p-4"
                            >
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id={`cat-${category}`}
                                        checked={
                                            allEnabled
                                                ? true
                                                : someEnabled
                                                  ? 'indeterminate'
                                                  : false
                                        }
                                        onCheckedChange={(checked) =>
                                            toggleCategory(
                                                category,
                                                checked === true,
                                            )
                                        }
                                    />
                                    <Label
                                        htmlFor={`cat-${category}`}
                                        className="cursor-pointer font-semibold"
                                    >
                                        {category}
                                    </Label>
                                </div>
                                <Separator />
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {Object.entries(perms).map(
                                        ([perm, description]) => (
                                            <div
                                                key={perm}
                                                className="flex items-center gap-2"
                                            >
                                                <Checkbox
                                                    id={`perm-${perm}`}
                                                    checked={
                                                        data.permissions[
                                                            perm
                                                        ] ?? false
                                                    }
                                                    onCheckedChange={() =>
                                                        togglePermission(perm)
                                                    }
                                                />
                                                <Label
                                                    htmlFor={`perm-${perm}`}
                                                    className="cursor-pointer text-sm"
                                                >
                                                    {description}
                                                </Label>
                                            </div>
                                        ),
                                    )}
                                </div>
                            </div>
                        );
                    },
                )}
            </div>

            <Button type="submit" disabled={processing} className="w-full">
                {isEditing ? 'Update Role' : 'Create Role'}
            </Button>
        </form>
    );
}
