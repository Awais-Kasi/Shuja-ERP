import { Link, router } from '@inertiajs/react';
import { ALargeSmall, BookOpenCheck, LogOut } from 'lucide-react';
import {
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
} from '@/components/ui/dropdown-menu';
import { UserInfo } from '@/components/user-info';
import { useFontSize } from '@/hooks/use-font-size';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { usePermissions } from '@/hooks/use-permissions';
import { accountNav, type NavEntry } from '@/lib/nav';
import { logout } from '@/routes';
import type { User } from '@/types';

type Props = {
    user: User;
    /** Called when a screen is chosen (closes the phone menu). */
    onNavigate?: () => void;
};

const ROW = 'flex min-h-11 w-full cursor-pointer items-center md:min-h-8';

/**
 * The account menu (tap your name at the bottom of the menu): Meri Maloomat,
 * Password, Rang, the admin screens the user may open, the printable guide and
 * log out. Screen names and icons come from lib/nav.ts.
 */
export function UserMenuContent({ user, onNavigate }: Props) {
    const cleanup = useMobileNavigation();
    const { can } = usePermissions();
    const { personal, admin } = accountNav(can);
    const { option: textSize, cycleFontSize } = useFontSize();

    const handleLogout = () => {
        cleanup();
        router.flushAll();
    };

    const chosen = () => {
        cleanup();
        onNavigate?.();
    };

    const linkRow = (item: NavEntry) => (
        <DropdownMenuItem key={item.key} asChild>
            <Link className={ROW} href={item.href} prefetch onClick={chosen}>
                <item.icon className="mr-2" />
                {item.label}
            </Link>
        </DropdownMenuItem>
    );

    return (
        <>
            <DropdownMenuLabel className="p-0 font-normal">
                <div className="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
                    <UserInfo user={user} showEmail={true} />
                </div>
            </DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
                {personal.map(linkRow)}
                {/* Aam → Bara → Bohat Bara; the menu stays open to see it change. */}
                <DropdownMenuItem
                    className={ROW}
                    onSelect={(e) => {
                        e.preventDefault();
                        cycleFontSize();
                    }}
                >
                    <ALargeSmall className="mr-2" />
                    Likhai bari / choti
                    <span className="text-muted-foreground ml-auto pl-3 text-xs">
                        {textSize.glyph} · {textSize.label}
                    </span>
                </DropdownMenuItem>
            </DropdownMenuGroup>
            {admin.length > 0 && (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuGroup>{admin.map(linkRow)}</DropdownMenuGroup>
                </>
            )}
            <DropdownMenuSeparator />
            <DropdownMenuItem asChild>
                {/* Printable quick-start sheet; opens in its own tab. */}
                <a
                    className={ROW}
                    href="/guide"
                    target="_blank"
                    rel="noopener"
                    onClick={chosen}
                >
                    <BookOpenCheck className="mr-2" />
                    Madad Guide (chaapein)
                </a>
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem asChild>
                <Link
                    className={ROW}
                    href={logout()}
                    as="button"
                    onClick={handleLogout}
                    data-test="logout-button"
                >
                    <LogOut className="mr-2" />
                    Bahar niklein (Log out)
                </Link>
            </DropdownMenuItem>
        </>
    );
}
