import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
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

type Team = { id: number; name: string };
type Project = { id: number; name: string; team: Team & { is_personal: boolean } };
type Props = { projects: Project[]; availableTeams: Team[] };
const baseUrl = '/settings/projects';

function MoveProject({ project, teams }: { project: Project; teams: Team[] }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ team_id: '', source_team_id: project.team.id });
    const destinations = teams.filter((team) => team.id !== project.team.id);
    const destination = destinations.find((team) => String(team.id) === form.data.team_id);

    if (destinations.length === 0) {
        return <p className="text-xs text-muted-foreground">No eligible shared destination team.</p>;
    }

    return (
        <Dialog open={open} onOpenChange={(next) => {
            if (!form.processing) {
                setOpen(next);
                if (!next) {
                    form.reset();
                    form.clearErrors();
                }
            }
        }}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">Move project</Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Move {project.name}</DialogTitle>
                    <DialogDescription>
                        Move this project and all its monitoring data out of {project.team.name}.
                        Members of the destination team will gain access to its data.
                        The API token and monitoring history stay with the project.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor={'destination-' + project.id}>Destination team</Label>
                    <Select value={form.data.team_id} onValueChange={(value) => form.setData('team_id', value)}>
                        <SelectTrigger id={'destination-' + project.id} className="w-full">
                            <SelectValue placeholder="Select shared team" />
                        </SelectTrigger>
                        <SelectContent>
                            {destinations.map((team) => (
                                <SelectItem key={team.id} value={String(team.id)}>{team.name}</SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <InputError message={form.errors.team_id} />
                </div>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="secondary" disabled={form.processing}>Cancel</Button>
                    </DialogClose>
                    <Button disabled={!destination || form.processing}
                        onClick={() => {
                            form.transform((data) => ({ ...data, source_team_id: project.team.id }));
                            form.patch(baseUrl + '/' + project.id + '/transfer', {
                                preserveScroll: true,
                                onSuccess: () => { form.reset(); setOpen(false); },
                            });
                        }}>
                        Confirm move
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function InstanceProjects({ projects, availableTeams }: Props) {
    const [search, setSearch] = useState('');
    const matching = projects.filter((project) =>
        (project.name + ' ' + project.team.name).toLowerCase().includes(search.toLowerCase()),
    );

    return (
        <>
            <Head title="Projects" />
            <div className="space-y-6">
                <Heading variant="small" title="Projects"
                    description="Manage all projects, including personal projects. Monitoring data remains accessible through the project's team." />
                <Input aria-label="Search projects" placeholder="Search projects or teams"
                    value={search} onChange={(event) => setSearch(event.target.value)} />
                <ul className="divide-y divide-border rounded-lg border border-border">
                    {matching.map((project) => (
                        <li key={project.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                            <div className="min-w-0">
                                <p className="break-all font-medium">{project.name}</p>
                                <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                    {project.team.name}
                                    {project.team.is_personal && <Badge variant="outline">Personal</Badge>}
                                </div>
                            </div>
                            <MoveProject project={project} teams={availableTeams} />
                        </li>
                    ))}
                    {matching.length === 0 && <li className="p-4 text-sm text-muted-foreground">No matching projects.</li>}
                </ul>
            </div>
        </>
    );
}

InstanceProjects.layout = { breadcrumbs: [{ title: 'Projects', href: baseUrl }] };
