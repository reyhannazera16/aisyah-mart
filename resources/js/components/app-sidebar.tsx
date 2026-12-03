import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarRail,
} from '@/components/ui/sidebar';
import { useWorkspace } from '@/hooks/use-workspace';
import { navigation } from '@/lib/navigation';
import { applyHidden, kasirGroups } from '@/lib/sidebar-config';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import AppLogo from './app-logo';

export function AppSidebar() {
    const { mode, home } = useWorkspace();
    // pengaturan admin per peran (Admin → Pengaturan Sidebar)
    const cfg = (usePage<SharedData>().props.auth.user?.sidebar as { hidden: string[]; kasir: string[] | null } | undefined) ?? {
        hidden: [],
        kasir: null,
    };

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={home} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain groups={mode === 'kasir' ? kasirGroups(cfg.kasir) : applyHidden(navigation, cfg.hidden)} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
            <SidebarRail />
        </Sidebar>
    );
}
