import { OrderReference } from '../../components/OrderReference';
import React, { useState } from 'react';
import { useApp } from '../../context/AppContext';
import { useNavigate } from 'react-router-dom';
import { RotateCcw } from 'lucide-react';
import { EmptyState } from '../../components/EmptyState';

export const OrdersPage: React.FC = () => {
  const { orders, addToCart, products, addToast, locations, addLocation } = useApp();
  const navigate = useNavigate();

  const [activeTab, setActiveTab] = useState<'All' | 'Active' | 'Delivered' | 'Cancelled'>('All');

  const filteredOrders = orders.filter((o) => {
    if (activeTab === 'Active') return o.status === 'Active';
    if (activeTab === 'Delivered') return o.status === 'Delivered';
    if (activeTab === 'Cancelled') return o.status === 'Cancelled';
    return true;
  });

  return (
    <div className="min-h-screen bg-white text-black py-8 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto text-left space-y-8">
      
      <div className="border-b border-neutral-200 pb-4">
        <span className="text-xs font-bold uppercase tracking-widest text-neutral-400">Purchase History</span>
        <h1 className="text-3xl font-extrabold text-black tracking-tight mt-1">My Orders</h1>
      </div>

      {/* Tabs */}
      <div className="flex p-1 bg-neutral-100 border border-neutral-200 rounded-2xl max-w-md">
        {['All', 'Active', 'Delivered', 'Cancelled'].map((tab) => (
          <button
            key={tab}
            onClick={() => setActiveTab(tab as any)}
            className={`flex-1 py-2 text-xs font-bold rounded-xl transition-all cursor-pointer ${
              activeTab === tab ? 'bg-black text-white shadow-subtle' : 'text-neutral-600 hover:text-black'
            }`}
          >
            {tab}
          </button>
        ))}
      </div>

      {filteredOrders.length === 0 ? (
        <EmptyState
          type="cart"
          title={`No ${activeTab} Orders`}
          description="Order authentic homemade pickles, sweets, and snacks to view order details here."
          onAction={() => navigate('/products')}
          actionLabel="Shop Products"
        />
      ) : (
        <div className="space-y-6">
          {filteredOrders.map((ord) => (
            <div key={ord.id} className="bg-white border border-neutral-200 rounded-3xl p-6 shadow-subtle hover:border-black transition-all space-y-4">
              
              <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-neutral-100 pb-4">
                <div>
                  <OrderReference number={ord.orderNumber} />
                  <p className="text-xs text-neutral-400 font-mono">Placed on {ord.date}</p>
                </div>

                <div className="flex items-center gap-3">
                  <span className={`text-[10px] font-extrabold uppercase px-3 py-1 rounded-full ${
                    ord.status === 'Active' ? 'bg-black text-white' : ord.status === 'Delivered' ? 'bg-neutral-100 text-black border border-neutral-300' : 'bg-neutral-200 text-neutral-600'
                  }`}>
                    ● {ord.status}
                  </span>
                  <span className="text-base font-extrabold font-mono text-black">₹{ord.total}</span>
                </div>
              </div>

              <div className="space-y-2">
                {ord.items.map((item, idx) => (
                  <div key={idx} className="flex items-center justify-between text-xs text-neutral-700">
                    <div className="flex items-center gap-2">
                      <img src={item.product.image} alt="" className="h-12 w-12 rounded-lg object-cover shrink-0" />
                      <span className="font-mono font-bold text-black">{item.quantity}x</span>
                      <span className="font-semibold text-black">{item.product.name} ({item.selectedWeight})</span>
                    </div>
                    <span className="font-mono text-neutral-500">₹{item.unitPrice * item.quantity}</span>
                  </div>
                ))}
              </div>

              {ord.deliveryAddress?.address && (
                <div className="text-xs text-neutral-600 break-words">
                  <p>{ord.deliveryAddress.address}, {ord.deliveryAddress.city} {ord.deliveryAddress.pincode}</p>
                  {!locations.some(loc => loc.address === ord.deliveryAddress.address &&
                    loc.city === ord.deliveryAddress.city && loc.pincode === ord.deliveryAddress.pincode) &&
                    <button type="button" className="py-2 font-semibold underline text-black" onClick={async () => {
                      const { address, city, pincode } = ord.deliveryAddress;
                      try { await addLocation({ label: 'Order Address', address, city, pincode }); }
                      catch { addToast('Could not save address', 'Check your address in My account and try again.', 'error'); }
                    }}>Save this delivery address</button>}
                </div>
              )}

              <div className="pt-3 border-t border-neutral-100 flex items-center justify-between gap-2 flex-wrap">
                <span className="text-xs text-neutral-500 font-medium">Payment: {ord.paymentMethod}</span>
                <div className="flex items-center gap-2">
                  <button
                    onClick={() => navigate(`/track-order?id=${ord.orderNumber}`)}
                    className="py-2.5 px-3.5 min-h-[40px] bg-neutral-100 hover:bg-neutral-200 border border-neutral-300 text-black text-xs font-extrabold rounded-xl transition-all flex items-center gap-1 cursor-pointer active:scale-95"
                  >
                    <span>Track Order</span>
                  </button>
                  <button
                    onClick={() => {
                      const items = ord.items.map(item => ({
                        ...item, product: products.find(product => product.id === item.product.id)
                      }));
                      if (items.some(item => !item.product || item.product.outOfStock || item.product.isHidden ||
                        !item.product.weightOptions.some(option => option.weight === item.selectedWeight))) {
                        addToast('Check availability', 'An item or weight is unavailable. Please choose another option.', 'info');
                        return;
                      }
                      items.forEach(item => addToCart(item.product!, item.selectedWeight, item.quantity));
                      navigate('/cart');
                    }}
                    className="py-2.5 px-3.5 min-h-[40px] bg-black text-white hover:bg-neutral-800 text-xs font-extrabold rounded-xl transition-all flex items-center gap-1.5 cursor-pointer active:scale-95"
                  >
                    <RotateCcw className="w-3.5 h-3.5" />
                    <span>Reorder</span>
                  </button>
                </div>
              </div>

            </div>
          ))}
        </div>
      )}

    </div>
  );
};
