import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Copy } from 'lucide-react';

export function OrderReference({ number, track = false }: { number: string; track?: boolean }) {
  const [feedback, setFeedback] = useState('');
  async function copy() {
    try {
      await navigator.clipboard.writeText(number);
      setFeedback('Copied');
    } catch {
      setFeedback('Select and copy the order ID above.');
    }
  }

  return <div className="min-w-0 space-y-1">
    <p className="text-xs font-semibold text-neutral-600">Order ID</p>
    <p className="select-all break-all font-mono text-sm font-bold">{number}</p>
    <div className="flex items-center flex-wrap gap-x-4 text-xs font-semibold print:hidden">
      <button type="button" onClick={copy} className="flex items-center gap-1 py-2">
        <Copy size={14} />Copy ID
      </button>
      {track && <Link className="underline" to={'/track-order?id=' + encodeURIComponent(number)}>Track order</Link>}
      <span role="status">{feedback}</span>
    </div>
  </div>;
}
