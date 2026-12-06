import type { SVGProps } from "react";
import { BRANDS } from "@/Components/icons/BrandIcon";

/**
 * The Shopify bag in one color (the current text color), sized like the lucide icons next to it.
 */
export function ShopifyIcon({ className, ...props }: SVGProps<SVGSVGElement>) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="currentColor"
            aria-hidden="true"
            className={className}
            {...props}
        >
            <path d={BRANDS.shopify.path} />
        </svg>
    );
}
