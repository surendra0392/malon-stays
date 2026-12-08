import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import type { User } from '@/types';

export function UserInfo({
    user,
    showEmail = false,
}: {
    user: User;
    showEmail?: boolean;
}) {
    const getInitials = useInitials();

    return (
        <>
            <Avatar className="size-8 shrink-0 overflow-hidden rounded-full border border-brand-warm">
                {user.avatar && (
                    <AvatarImage src={user.avatar} alt={user.name} />
                )}
                <AvatarFallback className="rounded-full bg-brand-warm/65 font-heading text-xs font-bold text-brand-ink">
                    {getInitials(user.name)}
                </AvatarFallback>
            </Avatar>
            <div className="grid flex-1 text-left text-sm leading-tight">
                <span className="truncate font-heading font-semibold text-brand-ink dark:text-foreground">
                    {user.name}
                </span>
                {showEmail && (
                    <span className="truncate text-xs text-brand-ink-muted dark:text-muted-foreground">
                        {user.email}
                    </span>
                )}
            </div>
        </>
    );
}
