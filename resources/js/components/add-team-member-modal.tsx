import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { RoleOption, Team } from '@/types';

type Props = {
    team: Team;
    roles: RoleOption[];
    mailReady: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

export default function AddTeamMemberModal({
    team,
    roles,
    mailReady,
    open,
    onOpenChange,
}: Props) {
    const form = useForm({ email: '', name: '', role: 'member' });

    function changeOpen(nextOpen: boolean) {
        if (!nextOpen) {
            form.reset();
            form.clearErrors();
        }
        onOpenChange(nextOpen);
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post('/settings/teams/' + encodeURIComponent(team.slug) + '/members', {
            preserveScroll: true,
            onSuccess: () => changeOpen(false),
        });
    }

    return (
        <Dialog open={open} onOpenChange={changeOpen}>
            <DialogContent>
                <form className="space-y-5" onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>Add a team member</DialogTitle>
                        <DialogDescription>
                            Add an existing account by email, or enter a name to
                            create a new account for {team.name}.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="add-member-email">Email address</Label>
                        <Input
                            id="add-member-email"
                            type="email"
                            value={form.data.email}
                            onChange={(event) => form.setData('email', event.target.value)}
                            required
                        />
                        <InputError message={form.errors.email} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="add-member-name">Name (new account only)</Label>
                        <Input
                            id="add-member-name"
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="add-member-role">Role</Label>
                        <Select value={form.data.role} onValueChange={(value) => form.setData('role', value)}>
                            <SelectTrigger id="add-member-role" className="w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {roles.map((role) => (
                                    <SelectItem key={role.value} value={role.value}>
                                        {role.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.role} />
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {mailReady
                            ? 'New accounts receive a password setup email. Existing accounts keep their existing login.'
                            : 'Email delivery is not configured. New accounts remain pending until setup email can be sent.'}
                    </p>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">Cancel</Button>
                        </DialogClose>
                        <Button type="submit" disabled={form.processing}>Add member</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
