import { useEffect } from 'react';

type ChunkRetryWidgetProps = {
  onReady: () => void;
};

export default function ChunkRetryWidget({ onReady }: ChunkRetryWidgetProps) {
  useEffect(() => {
    onReady();
  }, [onReady]);

  return <output data-testid="widget-committed">ready</output>;
}
