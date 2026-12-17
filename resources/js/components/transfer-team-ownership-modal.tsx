import { useForm } from '@inertiajs/react';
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
import type { Team, TeamMember } from '@/types';

export default function TransferTeamOwnershipModal({
    team,
    member,
    onClose,
}: {
    team: Team;
    member: TeamMember | null;
    onClose: () => void;
}) {
    const form = useForm({});

    function transfer() {
        if (!member) {
            return;
        }

        form.post('/settings/teams/' + encodeURIComponent(team.slug) + '/members/' + member.id + '/transfer-ownership', {
            preserveScroll: true,
            onSuccess: onClose,
        });
    }

    return (
        <Dialog open={member !== null} onOpenChange={(open) => {
            if (!open && !form.processing) {
                onClose();
            }
        }}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Transfer team ownership</DialogTitle>
                    <DialogDescription>
                        Make <strong>{member?.name}</strong> the owner of {team.name}?
                        You will become a team admin and will no longer be able to
                        change roles or delete this team. Projects and data stay with the team.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="secondary" disabled={form.processing}>Cancel</Button>
                    </DialogClose>
                    <Button variant="destructive" disabled={form.processing} onClick={transfer}>
                        Transfer ownership
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
