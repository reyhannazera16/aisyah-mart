import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
} from '@/components/ui/sidebar';
import { useCan } from '@/hooks/use-can';
import { type NavGroup, type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

const isActive = (url: string, current: string) => {
    const path = current.split('?')[0];
    return path === url || path.startsWith(url + '/');
};

export function NavMain({ groups }: { groups: NavGroup[] }) {
    const page = usePage();
    const can = useCan();

    return (
        <>
            {groups.map((group) => {
                const items = group.items.filter((i) => can(i.permission));
                if (items.length === 0) return null;
                return (
                    <SidebarGroup key={group.title} className="px-2 py-1">
                        <SidebarGroupLabel>{group.title}</SidebarGroupLabel>
                        <SidebarMenu>
                            {items.map((item) => (
                                <NavEntry key={item.title} item={item} current={page.url} can={can} />
                            ))}
                        </SidebarMenu>
                    </SidebarGroup>
                );
            })}
        </>
    );
}

function NavEntry({ item, current, can }: { item: NavItem; current: string; can: ReturnType<typeof useCan> }) {
    const children = (item.children ?? []).filter((c) => can(c.permission));

    if (item.soon) {
        return (
            <SidebarMenuItem>
                <SidebarMenuButton disabled tooltip={`${item.title} — segera hadir`} className="opacity-60">
                    {item.icon && <item.icon />}
                    <span>{item.title}</span>
                </SidebarMenuButton>
                <SidebarMenuBadge className="text-[10px] font-medium">Segera</SidebarMenuBadge>
            </SidebarMenuItem>
        );
    }

    if (children.length > 1) {
        const open = children.some((c) => isActive(c.url, current));
        // sub-menu aktif = URL anak terpanjang yang menjadi awalan path saat ini (mis. /inventory/in/5 → Barang Masuk)
        const activeChild = children.filter((c) => isActive(c.url, current)).sort((a, b) => b.url.length - a.url.length)[0]?.url;
        return (
            <Collapsible asChild defaultOpen={open} className="group/collapsible">
                <SidebarMenuItem>
                    <CollapsibleTrigger asChild>
                        <SidebarMenuButton tooltip={item.title} isActive={open}>
                            {item.icon && <item.icon />}
                            <span>{item.title}</span>
                            <ChevronRight className="ml-auto transition-transform duration-200 group-data-[state=open]/collapsible:rotate-90" />
                        </SidebarMenuButton>
                    </CollapsibleTrigger>
                    <CollapsibleContent>
                        <SidebarMenuSub>
                            {children.map((c) => (
                                <SidebarMenuSubItem key={c.url}>
                                    <SidebarMenuSubButton asChild isActive={activeChild === c.url}>
                                        <Link href={c.url} prefetch>
                                            <span>{c.title}</span>
                                        </Link>
                                    </SidebarMenuSubButton>
                                </SidebarMenuSubItem>
                            ))}
                        </SidebarMenuSub>
                    </CollapsibleContent>
                </SidebarMenuItem>
            </Collapsible>
        );
    }

    return (
        <SidebarMenuItem>
            <SidebarMenuButton asChild isActive={isActive(item.url, current)} tooltip={item.title}>
                <Link href={item.url} prefetch>
                    {item.icon && <item.icon />}
                    <span>{item.title}</span>
                </Link>
            </SidebarMenuButton>
        </SidebarMenuItem>
    );
}
