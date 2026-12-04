import type { ReactNode } from "react";

/** A full-screen task in its own tab (the website editor): no tab bar or sidebar around it. */
export default function FocusLayout({ children }: { children: ReactNode }) {
    return <>{children}</>;
}
