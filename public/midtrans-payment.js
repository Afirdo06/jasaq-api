/**
 * Midtrans Payment Integration Example
 * 
 * File ini menunjukkan cara mengintegrasikan Midtrans di frontend
 * Cocok untuk React, Vue, atau vanilla JavaScript
 */

// ============================================
// 1. LOAD MIDTRANS SNAP (di HTML atau dynamically)
// ============================================
function loadMidtransSnap() {
  return new Promise((resolve) => {
    if (window.snap) {
      resolve();
    } else {
      const script = document.createElement('script');
      script.src = 'https://app.midtrans.com/snap/snap.js';
      script.setAttribute('data-client-key', 'Mid-client-YrnC3RXEyEF_5wpd');
      script.onload = () => resolve();
      document.body.appendChild(script);
    }
  });
}

// ============================================
// 2. REQUEST PAYMENT TOKEN DARI BACKEND
// ============================================
async function getPaymentToken(orderId, authToken) {
  try {
    const response = await fetch('/api/payments/create-transaction', {
      method: 'POST',
      headers: {
        'Authorization': `Bearer ${authToken}`,
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      },
      body: JSON.stringify({
        order_id: orderId
      })
    });

    if (!response.ok) {
      const error = await response.json();
      throw new Error(error.message || 'Failed to create payment token');
    }

    return await response.json();
  } catch (error) {
    console.error('Error getting payment token:', error);
    throw error;
  }
}

// ============================================
// 3. PROSES PEMBAYARAN DENGAN SNAP
// ============================================
async function processPayment(orderId, authToken) {
  try {
    // Load Midtrans Snap
    await loadMidtransSnap();

    // Get payment token
    console.log('Getting payment token...');
    const paymentResponse = await getPaymentToken(orderId, authToken);

    if (paymentResponse.status !== 'success') {
      throw new Error(paymentResponse.message || 'Failed to get payment token');
    }

    const snapToken = paymentResponse.data.snap_token;
    console.log('Snap token received:', snapToken);

    // Show Midtrans Snap
    return new Promise((resolve, reject) => {
      window.snap.pay(snapToken, {
        onSuccess: function(result) {
          console.log('Payment Success:', result);
          resolve({
            status: 'success',
            data: result
          });
        },
        onPending: function(result) {
          console.log('Payment Pending:', result);
          resolve({
            status: 'pending',
            data: result
          });
        },
        onError: function(result) {
          console.error('Payment Error:', result);
          reject(new Error('Payment failed'));
        },
        onClose: function() {
          console.log('Payment window closed');
          reject(new Error('Payment window closed'));
        }
      });
    });
  } catch (error) {
    console.error('Error processing payment:', error);
    throw error;
  }
}

// ============================================
// 4. CARI PAYMENT STATUS (OPTIONAL)
// ============================================
async function getPaymentStatus(orderId, authToken) {
  try {
    const response = await fetch(`/api/payments/${orderId}`, {
      method: 'GET',
      headers: {
        'Authorization': `Bearer ${authToken}`,
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      }
    });

    if (!response.ok) {
      throw new Error('Failed to fetch payment status');
    }

    return await response.json();
  } catch (error) {
    console.error('Error getting payment status:', error);
    throw error;
  }
}

// ============================================
// 5. CONTOH IMPLEMENTASI DI REACT
// ============================================
// import React, { useState } from 'react';

// export function PaymentButton({ orderId, token }) {
//   const [loading, setLoading] = useState(false);
//   const [error, setError] = useState(null);

//   const handlePayment = async () => {
//     try {
//       setLoading(true);
//       setError(null);

//       const result = await processPayment(orderId, token);

//       if (result.status === 'success') {
//         alert('Pembayaran berhasil! 🎉');
//         // Redirect ke halaman sukses atau refresh order
//         window.location.href = '/orders/' + orderId;
//       } else if (result.status === 'pending') {
//         alert('Pembayaran dalam proses...');
//       }
//     } catch (err) {
//       setError(err.message);
//       console.error(err);
//     } finally {
//       setLoading(false);
//     }
//   };

//   return (
//     <div>
//       {error && <div style={{ color: 'red' }}>{error}</div>}
//       <button 
//         onClick={handlePayment} 
//         disabled={loading}
//       >
//         {loading ? 'Processing...' : 'Bayar Sekarang'}
//       </button>
//     </div>
//   );
// }

// ============================================
// 6. CONTOH IMPLEMENTASI DI VUE
// ============================================
// <template>
//   <div>
//     <button 
//       @click="handlePayment"
//       :disabled="loading"
//       class="btn btn-primary"
//     >
//       {{ loading ? 'Processing...' : 'Bayar Sekarang' }}
//     </button>
//     <div v-if="error" class="alert alert-danger">
//       {{ error }}
//     </div>
//   </div>
// </template>

// <script>
// export default {
//   props: {
//     orderId: Number,
//     token: String
//   },
//   data() {
//     return {
//       loading: false,
//       error: null
//     }
//   },
//   methods: {
//     async handlePayment() {
//       try {
//         this.loading = true;
//         this.error = null;

//         const result = await processPayment(this.orderId, this.token);

//         if (result.status === 'success') {
//           this.$notify.success('Pembayaran berhasil!');
//           this.$router.push(`/orders/${this.orderId}`);
//         }
//       } catch (err) {
//         this.error = err.message;
//       } finally {
//         this.loading = false;
//       }
//     }
//   }
// }
// </script>

// ============================================
// 7. UTILITY FUNCTION - POLLING STATUS
// ============================================
async function pollPaymentStatus(orderId, authToken, maxAttempts = 30) {
  let attempts = 0;

  return new Promise((resolve, reject) => {
    const interval = setInterval(async () => {
      try {
        attempts++;
        console.log(`Checking payment status... (${attempts}/${maxAttempts})`);

        const response = await getPaymentStatus(orderId, authToken);
        const payment = response.data;

        if (payment.transaction_status === 'settlement' || 
            payment.transaction_status === 'capture') {
          clearInterval(interval);
          resolve({
            status: 'success',
            payment: payment
          });
        } else if (payment.transaction_status === 'deny' || 
                   payment.transaction_status === 'cancel' ||
                   payment.transaction_status === 'expire') {
          clearInterval(interval);
          reject(new Error(`Payment ${payment.transaction_status}`));
        }

        if (attempts >= maxAttempts) {
          clearInterval(interval);
          reject(new Error('Payment status check timeout'));
        }
      } catch (error) {
        console.error('Error polling status:', error);
        if (attempts >= maxAttempts) {
          clearInterval(interval);
          reject(error);
        }
      }
    }, 2000); // Check setiap 2 detik
  });
}

// ============================================
// 8. CONTOH PENGGUNAAN LENGKAP
// ============================================
/*
async function completeOrderPayment(orderId, authToken) {
  try {
    console.log('Starting payment process for order:', orderId);

    // Step 1: Show payment UI
    const paymentResult = await processPayment(orderId, authToken);

    if (paymentResult.status === 'success') {
      console.log('Payment completed! Polling status...');

      // Step 2: Poll untuk confirm payment sudah di-update di backend
      const statusResult = await pollPaymentStatus(orderId, authToken);

      console.log('Payment settled:', statusResult);
      alert('Pembayaran berhasil! Silakan tunggu barang disiapkan.');
      
      // Step 3: Redirect atau refresh
      location.reload();
    } else {
      console.log('Payment pending or failed');
    }
  } catch (error) {
    console.error('Payment process failed:', error);
    alert('Pembayaran gagal: ' + error.message);
  }
}

// Usage:
// await completeOrderPayment(123, 'user-auth-token');
*/

// Export untuk digunakan di modul lain
export {
  loadMidtransSnap,
  getPaymentToken,
  processPayment,
  getPaymentStatus,
  pollPaymentStatus
};
