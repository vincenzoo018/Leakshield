import { useFlashToast } from '@/hooks/use-flash-toast';
import { useAppearance } from '@/hooks/use-appearance';
import { Toaster as Sonner, type ToasterProps } from 'sonner';

function Toaster({ ...props }: ToasterProps) {
    const { appearance } = useAppearance();

    useFlashToast();

    return (
        <Sonner
            theme={appearance}
            className="toaster group"
            position="top-right"
            duration={6000}
            // Each type uses the colours below (and its description the same text colour), so an error never looks like a success
            richColors
            style={
                {
                    '--normal-bg': '#0066cc',
                    '--normal-text': '#ffffff',
                    '--normal-border': '#0055b3',
                    '--success-bg': '#0066cc',
                    '--success-text': '#ffffff',
                    '--success-border': '#0055b3',
                    '--info-bg': '#0066cc',
                    '--info-text': '#ffffff',
                    '--info-border': '#0055b3',
                    '--error-bg': '#dc2626',
                    '--error-text': '#ffffff',
                    '--error-border': '#b91c1c',
                } as React.CSSProperties
            }
            {...props}
        />
    );
}

export { Toaster };
