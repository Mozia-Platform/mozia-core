import AppLogoIcon from './app-logo-icon';

export default function AppLogo() {
    return (
        <>
            <div className="flex aspect-square size-8 items-center justify-center overflow-hidden rounded-md">
                <AppLogoIcon className="size-8 object-contain" alt="" />
            </div>
            <div className="ml-1 grid flex-1 text-left text-sm">
                <span className="mb-0.5 truncate text-[0.9375rem] leading-tight font-bold tracking-tight">
                    Mozia
                </span>
                <span className="truncate text-xs leading-none text-muted-foreground">
                    Self-hosted Core
                </span>
            </div>
        </>
    );
}
