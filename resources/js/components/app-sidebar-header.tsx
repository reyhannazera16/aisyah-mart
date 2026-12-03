import AppearanceToggleDropdown from '@/components/appearance-dropdown';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { NotificationBell } from '@/components/notification-bell';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useCan } from '@/hooks/use-can';
import { useWorkspace } from '@/hooks/use-workspace';
import { quickActions } from '@/lib/navigation';
import { type BreadcrumbItem as BreadcrumbItemType } from '@/types';
import { Link } from '@inertiajs/react';
import { Plus, Search } from 'lucide-react';

export function AppSidebarHeader({ breadcrumbs = [] }: { breadcrumbs?: BreadcrumbItemType[] }) {
    const can = useCan();
    const { mode } = useWorkspace();
    // mode kasir: tanpa menu "Buat Baru" back office
    const actions = mode === 'kasir' ? [] : quickActions.filter((a) => can(a.permission));

    return (
        <header className="bg-background/80 sticky top-0 z-20 flex h-14 shrink-0 items-center gap-2 border-b px-3 backdrop-blur md:px-6">
            <SidebarTrigger className="-ml-1" />
            <div className="hidden min-w-0 flex-1 sm:block">
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="ml-auto flex shrink-0 items-center gap-1 sm:gap-2">
                <AppearanceToggleDropdown />
                <NotificationBell />
                <button
                    type="button"
                    onClick={() => window.dispatchEvent(new Event('open-command-menu'))}
                    className="text-muted-foreground hover:bg-muted flex h-9 shrink-0 items-center gap-2 rounded-md border px-3 text-sm transition-colors xl:w-64"
                    aria-label="Cari"
                >
                    <Search className="size-4" />
                    <span className="hidden xl:inline">Cari apa saja…</span>
                    <kbd className="bg-muted ml-auto hidden rounded border px-1.5 text-[10px] font-medium xl:inline">Ctrl K</kbd>
                </button>
                {actions.length > 0 && (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button size="sm" className="h-9">
                                <Plus />
                                <span className="hidden lg:inline">Buat Baru</span>
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-52">
                            <DropdownMenuLabel>Aksi cepat</DropdownMenuLabel>
                            {actions.map((a) => (
                                <DropdownMenuItem key={a.url} asChild>
                                    <Link href={a.url}>
                                        <a.icon className="mr-2 size-4" />
                                        {a.title}
                                    </Link>
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
        </header>
    );
}
