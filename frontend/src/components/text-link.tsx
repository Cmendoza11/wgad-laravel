import { cn } from '@/lib/utils';
import { ComponentProps } from 'react';
import { Link } from 'react-router';

type LinkProps = ComponentProps<typeof Link>;

export default function TextLink({ className = '', children, ...props }: LinkProps) {
    return (
        <Link
            className={cn(
                'text-primary decoration-primary/30 font-medium underline underline-offset-4 transition-colors duration-200 ease-out hover:decoration-current!',
                className,
            )}
            {...props}
        >
            {children}
        </Link>
    );
}
