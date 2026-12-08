import BrandLogo, { type BrandLogoTone } from '@/components/brand/brand-logo';

type AppLogoIconProps = {
    className?: string;
    tone?: BrandLogoTone;
    alt?: string;
};

export default function AppLogoIcon({
    className,
    tone,
    alt = 'MalonStays',
}: AppLogoIconProps) {
    return (
        <BrandLogo variant="icon" tone={tone} alt={alt} className={className} />
    );
}
