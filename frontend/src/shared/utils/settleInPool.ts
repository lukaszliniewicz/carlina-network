/**
 * Runs `task` for each item with at most `limit` in flight, and returns every outcome in the order of the
 * items. One failure does not stop the others, so a batch keeps what succeeded.
 */
export async function settleInPool<T, R>(
    items: readonly T[],
    limit: number,
    task: (item: T) => Promise<R>,
): Promise<PromiseSettledResult<R>[]> {
    const outcomes: PromiseSettledResult<R>[] = new Array(items.length);
    let next = 0;
    const worker = async () => {
        while (next < items.length) {
            const index = next++;
            try {
                outcomes[index] = { status: 'fulfilled', value: await task(items[index]) };
            } catch (reason) {
                outcomes[index] = { status: 'rejected', reason };
            }
        }
    };
    await Promise.all(Array.from({ length: Math.min(limit, items.length) }, worker));
    return outcomes;
}
