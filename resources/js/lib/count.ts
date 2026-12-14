/** A large count the way the app writes it: thousands separated by spaces ("60 000"). */
export function formatCount(count: number): string {
    return count.toLocaleString("en").replace(/,/g, " ");
}
