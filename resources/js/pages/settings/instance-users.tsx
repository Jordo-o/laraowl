import { Head, router, useForm } from '@inertiajs/react';
import { UserPlus } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { FormEvent } from 'react';
import type { RoleOption } from '@/types';

type Team = { id: number; name: string };
type Account = {
    id: number;
    name: string;
    email: string;
    password_setup_pending: boolean;
    teams: (Team & { role: string; is_personal: boolean })[];
};
type Props = {
    users: Account[];
    availableTeams: Team[];
    availableRoles: RoleOption[];
    setupExpiresMinutes: number;
    mailReady: boolean;
};

const baseUrl = '/settings/users';

function TeamFields({
    teams,
    roles,
    teamId,
    role,
    onTeam,
    onRole,
    optional = false,
    prefix,
}: {
    teams: Team[];
    roles: RoleOption[];
    teamId: string;
    role: string;
    onTeam: (value: string) => void;
    onRole: (value: string) => void;
    optional?: boolean;
    prefix: string;
}) {
    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <div className="grid gap-2">
                <Label htmlFor={prefix + '-team'}>Team</Label>
                <Select value={teamId} onValueChange={onTeam}>
                    <SelectTrigger id={prefix + '-team'} className="w-full">
                        <SelectValue placeholder="Select team" />
                    </SelectTrigger>
                    <SelectContent>
                        {optional && <SelectItem value="none">Personal team only</SelectItem>}
                        {teams.map((team) => (
                            <SelectItem key={team.id} value={String(team.id)}>
                                {team.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>
            <div className="grid gap-2">
                <Label htmlFor={prefix + '-role'}>Team role</Label>
                <Select value={role} onValueChange={onRole} disabled={!teamId || teamId === 'none'}>
                    <SelectTrigger id={prefix + '-role'} className="w-full">
                        <SelectValue placeholder="Select role" />
                    </SelectTrigger>
                    <SelectContent>
                        {roles.map((item) => (
                            <SelectItem key={item.value} value={item.value}>{item.label}</SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>
        </div>
    );
}

function AddMembership({ account, teams, roles }: { account: Account; teams: Team[]; roles: RoleOption[] }) {
    const form = useForm({ team_id: '', role: 'member' });
    const [expanded, setExpanded] = useState(false);
    const remaining = teams.filter((team) => !account.teams.some((memberTeam) => memberTeam.id === team.id));

    if (!remaining.length) {
        return null;
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(baseUrl + '/' + account.id + '/memberships', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setExpanded(false);
            },
        });
    }

    return expanded ? (
        <form className="mt-3 space-y-3" onSubmit={submit}>
            <TeamFields teams={remaining} roles={roles} prefix={'member-' + account.id}
                teamId={form.data.team_id} role={form.data.role}
                onTeam={(value) => form.setData('team_id', value)}
                onRole={(value) => form.setData('role', value)} />
            <InputError message={form.errors.team_id || form.errors.role} />
            <div className="flex gap-2">
                <Button type="submit" size="sm" disabled={form.processing || !form.data.team_id}>Add membership</Button>
                <Button type="button" size="sm" variant="ghost" onClick={() => setExpanded(false)}>Cancel</Button>
            </div>
        </form>
    ) : (
        <Button type="button" size="sm" variant="outline" onClick={() => setExpanded(true)}>Add to team</Button>
    );
}

export default function InstanceUsers({ users, availableTeams, availableRoles, setupExpiresMinutes, mailReady }: Props) {
    const form = useForm({ name: '', email: '', team_id: 'none', role: 'member' });
    const [generating, setGenerating] = useState<number | null>(null);
    const [search, setSearch] = useState('');

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((data) => ({ ...data, team_id: data.team_id === 'none' ? null : data.team_id }));
        form.post(baseUrl, { preserveScroll: true, onSuccess: () => form.reset() });
    }

    function regenerate(account: Account) {
        setGenerating(account.id);
        router.post(baseUrl + '/' + account.id + '/resend-setup', {}, {
            preserveScroll: true,
            onFinish: () => setGenerating(null),
        });
    }

    const matching = users.filter((account) => (account.name + ' ' + account.email).toLowerCase().includes(search.toLowerCase()));

    return (
        <>
            <Head title="Users" />
            <div className="space-y-8">
                <Heading variant="small" title="Users" description="Create accounts and manage team membership without public registration." />

                {!mailReady && (
                    <div className="rounded-lg border border-border bg-muted/30 p-4 text-sm">
                        Email delivery is not configured. Configure a delivery mailer (such as SMTP), then resend setup emails for pending accounts.
                    </div>
                )}

                <form className="space-y-4 rounded-lg border border-border p-4" onSubmit={submit}>
                    <h2 className="text-base font-semibold">Add user</h2>
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input id="name" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} required />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="email">Email address</Label>
                        <Input id="email" type="email" value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} required />
                        <InputError message={form.errors.email} />
                    </div>
                    <TeamFields teams={availableTeams} roles={availableRoles} prefix="new-user" optional
                        teamId={form.data.team_id} role={form.data.role}
                        onTeam={(value) => form.setData('team_id', value)}
                        onRole={(value) => form.setData('role', value)} />
                    <InputError message={form.errors.team_id || form.errors.role} />
                    <p className="text-sm text-muted-foreground">The user receives an email to choose their own password. The link can be used once and expires in {setupExpiresMinutes} minutes.</p>
                    <Button type="submit" disabled={form.processing}><UserPlus className="size-4" /> Create user</Button>
                </form>

                <div className="space-y-4">
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="text-base font-semibold">All users ({users.length})</h2>
                        <Input aria-label="Search users" placeholder="Search users" className="max-w-44" value={search} onChange={(event) => setSearch(event.target.value)} />
                    </div>
                    <ul className="divide-y divide-border rounded-lg border border-border">
                        {matching.map((account) => (
                            <li key={account.id} className="space-y-3 p-4">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <p className="break-all font-medium">{account.name}</p>
                                        <p className="break-all text-sm text-muted-foreground">{account.email}</p>
                                    </div>
                                    <Badge variant={account.password_setup_pending ? 'secondary' : 'outline'}>
                                        {account.password_setup_pending ? 'Setup pending' : 'Active'}
                                    </Badge>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {account.teams.filter((team) => !team.is_personal).map((team) => (
                                        <Badge key={team.id} variant="outline">{team.name} · {team.role}</Badge>
                                    ))}
                                    {!account.teams.some((team) => !team.is_personal) && <span className="text-xs text-muted-foreground">Personal team only</span>}
                                </div>
                                <div className="space-y-2">
                                    {account.password_setup_pending && <Button type="button" variant="outline" size="sm" disabled={!mailReady || generating !== null} onClick={() => regenerate(account)}>Resend setup email</Button>}
                                    <AddMembership account={account} teams={availableTeams} roles={availableRoles} />
                                </div>
                            </li>
                        ))}
                        {matching.length === 0 && <li className="p-4 text-sm text-muted-foreground">No matching users.</li>}
                    </ul>
                </div>
            </div>
        </>
    );
}

InstanceUsers.layout = { breadcrumbs: [{ title: 'Users', href: baseUrl }] };
