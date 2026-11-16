/* TechStore - shared data + UI logic (plain JS, no build step) */

const PRODUCTS = [
  { id: "s24", name: "Samsung Galaxy S24 128GB, Onyx Black", cat: "mobiles", price: 49999, mrp: 62999, rating: 4.5, reviews: 124, tags: ["featured", "best", "sale"], img: "https://placehold.co/400x400/f4f6f9/374151?text=Galaxy+S24", desc: "Flagship 6.2-inch AMOLED display, 50MP triple camera and all-day battery." },
  { id: "airdopes", name: "boAt Airdopes 141 with ENx Technology", cat: "audio", price: 2299, mrp: 3499, rating: 4.0, reviews: 98, tags: ["best", "sale"], img: "https://placehold.co/400x400/f4f6f9/374151?text=Airdopes+141", desc: "42 hours playback, ENx noise cancellation and low-latency gaming mode." },
  { id: "pulsego", name: "Noise Pulse Go Smart Watch", cat: "wearables", price: 3999, mrp: 5299, rating: 5.0, reviews: 210, tags: ["featured", "best"], img: "https://placehold.co/400x400/f4f6f9/374151?text=Pulse+Go", desc: "1.69-inch display, SpO2 and heart-rate tracking, 7-day battery life." },
  { id: "pavilion14", name: "HP Pavilion 14 Intel i5, 16GB RAM", cat: "laptops", price: 59999, mrp: 71999, rating: 4.5, reviews: 76, tags: ["featured", "new"], img: "https://placehold.co/400x400/f4f6f9/374151?text=Pavilion+14", desc: "13th-gen Intel i5, 16GB RAM, 512GB SSD and a 14-inch full-HD screen." },
  { id: "flip6", name: "JBL Flip 6 Portable Speaker", cat: "audio", price: 8999, mrp: 12999, rating: 4.0, reviews: 63, tags: ["sale"], img: "https://placehold.co/400x400/f4f6f9/374151?text=JBL+Flip+6", desc: "Bold JBL Pro sound, IP67 waterproof build and 12 hours of playtime." },
  { id: "iphone15", name: "Apple iPhone 15 128GB, Blue", cat: "mobiles", price: 71999, mrp: 79900, rating: 5.0, reviews: 342, tags: ["featured", "best", "new"], img: "https://placehold.co/400x400/f4f6f9/374151?text=iPhone+15", desc: "Dynamic Island, 48MP main camera and the A16 Bionic chip." },
  { id: "airpurifier", name: "Mi Smart Air Purifier 4", cat: "smart-home", price: 12499, mrp: 15999, rating: 4.0, reviews: 51, tags: ["new"], img: "https://placehold.co/400x400/f4f6f9/374151?text=Air+Purifier", desc: "True HEPA filter, app control and real-time air quality display." },
  { id: "canonm50", name: "Canon EOS M50 Mark II Mirrorless", cat: "cameras", price: 54990, mrp: 61995, rating: 4.5, reviews: 44, tags: ["featured"], img: "https://placehold.co/400x400/f4f6f9/374151?text=EOS+M50", desc: "24.1MP APS-C sensor, 4K video and a vari-angle touchscreen." },
  { id: "ps5ctrl", name: "Sony DualSense Wireless Controller", cat: "gaming", price: 5490, mrp: 6990, rating: 4.5, reviews: 187, tags: ["best", "sale"], img: "https://placehold.co/400x400/f4f6f9/374151?text=DualSense", desc: "Haptic feedback, adaptive triggers and a built-in microphone." },
  { id: "oledtv", name: "LG 55\" OLED evo 4K Smart TV", cat: "televisions", price: 124990, mrp: 159990, rating: 5.0, reviews: 29, tags: ["featured", "sale"], img: "https://placehold.co/400x400/f4f6f9/374151?text=LG+OLED+55", desc: "Self-lit OLED pixels, Dolby Vision and webOS with all major apps." },
  { id: "usbchub", name: "Anker 7-in-1 USB-C Hub", cat: "accessories", price: 3299, mrp: 4499, rating: 4.0, reviews: 112, tags: ["new"], img: "https://placehold.co/400x400/f4f6f9/374151?text=USB-C+Hub", desc: "HDMI 4K, 100W power delivery, SD reader and three USB ports." },
  { id: "airfryer", name: "Philips Digital Air Fryer 4.1L", cat: "appliances", price: 8999, mrp: 12995, rating: 4.5, reviews: 233, tags: ["best"], img: "https://placehold.co/400x400/f4f6f9/374151?text=Air+Fryer", desc: "Rapid Air technology for crispy food with up to 90% less fat." },
];

const CATEGORIES = [
  { slug: "laptops", name: "Laptops", icon: "fa-laptop" },
  { slug: "mobiles", name: "Mobiles", icon: "fa-mobile-screen" },
  { slug: "audio", name: "Audio", icon: "fa-headphones" },
  { slug: "wearables", name: "Wearables", icon: "fa-stopwatch" },
  { slug: "smart-home", name: "Smart Home", icon: "fa-house-signal" },
  { slug: "cameras", name: "Cameras", icon: "fa-camera" },
  { slug: "accessories", name: "Accessories", icon: "fa-plug" },
  { slug: "gaming", name: "Gaming", icon: "fa-gamepad" },
  { slug: "televisions", name: "Televisions", icon: "fa-tv" },
  { slug: "appliances", name: "Home Appliances", icon: "fa-blender" },
];

const ARTICLES = [
  { id: "top5-phones", title: "Top 5 Smartphones to Buy in 2024", excerpt: "Find the best smartphones for performance and value.", img: "https://placehold.co/400x300/f4f6f9/374151?text=Phones", body: "From flagship cameras to battery champions, these five phones cover every budget. We ranked them on real-world speed, camera output, software support and after-sales service." },
  { id: "choose-headphones", title: "How to Choose the Right Headphones", excerpt: "A complete guide to finding your perfect sound.", img: "https://placehold.co/400x300/f4f6f9/374151?text=Audio", body: "Over-ear, on-ear or in-ear? Start with how you listen. Commuters need active noise cancellation, gamers need low latency, and home listeners should chase comfort and soundstage." },
  { id: "laptop-buying", title: "Laptop Buying Guide for Students", excerpt: "Battery, weight and price - what actually matters.", img: "https://placehold.co/400x300/f4f6f9/374151?text=Laptops", body: "A student laptop should last a full day, weigh under 1.6kg and have at least 16GB of RAM. Everything else - touchscreens, discrete graphics - is optional." },
];

const FAQS = [
  { q: "How long does delivery take?", a: "Metro cities receive orders in 2-3 days. Other locations take 4-7 working days." },
  { q: "What is the return policy?", a: "Every product carries an easy 14-day return window from the delivery date." },
  { q: "Do you offer warranty?", a: "Yes, all products carry the full manufacturer warranty, plus our own support." },
  { q: "Which payment methods are accepted?", a: "UPI, cards, net banking, wallets and cash on delivery above 999." },
];

/* ---------- storage ---------- */
const store = {
  read(k, f) { try { return JSON.parse(localStorage.getItem(k)) ?? f; } catch { return f; } },
  write(k, v) { localStorage.setItem(k, JSON.stringify(v)); },
  cart() { return store.read("ts_cart", []); },
  wishlist() { return store.read("ts_wishlist", []); },
  user() { return store.read("ts_user", null); },
};

const money = (n) => "\u20B9" + n.toLocaleString("en-IN");
const product = (id) => PRODUCTS.find((p) => p.id === id);

function cartCount() { return store.cart().reduce((s, i) => s + i.qty, 0); }
function cartTotal() { return store.cart().reduce((s, i) => s + (product(i.id)?.price || 0) * i.qty, 0); }

function addToCart(id, qty = 1) {
  const cart = store.cart();
  const line = cart.find((i) => i.id === id);
  if (line) line.qty += qty; else cart.push({ id, qty });
  store.write("ts_cart", cart);
  refreshBadges();
  toast(product(id).name + " added to cart");
}
function setQty(id, qty) {
  let cart = store.cart();
  cart = qty <= 0 ? cart.filter((i) => i.id !== id) : cart.map((i) => (i.id === id ? { ...i, qty } : i));
  store.write("ts_cart", cart);
  refreshBadges();
}
function toggleWishlist(id) {
  const w = store.wishlist();
  const next = w.includes(id) ? w.filter((x) => x !== id) : w.concat(id);
  store.write("ts_wishlist", next);
  refreshBadges();
  toast(next.includes(id) ? "Saved to wishlist" : "Removed from wishlist");
  document.querySelectorAll('[data-wish="' + id + '"]').forEach((b) => {
    b.innerHTML = '<i class="' + (next.includes(id) ? "fas text-red-500" : "far") + ' fa-heart"></i>';
  });
}

function toast(msg) {
  let el = document.getElementById("toast");
  if (!el) {
    el = document.createElement("div");
    el.id = "toast";
    el.className = "fixed bottom-6 left-1/2 -translate-x-1/2 bg-[#111827] text-white text-sm px-5 py-3 rounded-lg shadow-lg z-50 opacity-0 transition-opacity";
    document.body.appendChild(el);
  }
  el.textContent = msg;
  el.style.opacity = "1";
  clearTimeout(el._t);
  el._t = setTimeout(() => (el.style.opacity = "0"), 1800);
}

/* ---------- shared chrome ---------- */
function stars(rating) {
  let out = "";
  for (let i = 1; i <= 5; i++) {
    if (rating >= i) out += '<i class="fas fa-star"></i>';
    else if (rating >= i - 0.5) out += '<i class="fas fa-star-half-alt"></i>';
    else out += '<i class="far fa-star text-gray-300"></i>';
  }
  return out;
}

function productCard(p) {
  const off = Math.round((1 - p.price / p.mrp) * 100);
  const wished = store.wishlist().includes(p.id);
  return `
  <div class="border border-gray-200 rounded-xl p-4 relative flex flex-col bg-white hover:shadow-lg transition">
    ${off > 0 ? `<span class="absolute top-3 left-3 bg-[#f05252] text-white text-[10px] font-bold px-2 py-0.5 rounded-sm z-10">${off}% OFF</span>` : ""}
    <button data-wish="${p.id}" onclick="toggleWishlist('${p.id}')" aria-label="Save to wishlist"
      class="absolute top-3 right-3 text-gray-400 hover:text-red-500 transition z-10"><i class="${wished ? "fas text-red-500" : "far"} fa-heart"></i></button>
    <a href="product.html?id=${p.id}" class="h-32 md:h-40 flex items-center justify-center my-4">
      <img src="${p.img}" alt="${p.name}" loading="lazy" class="h-full object-contain">
    </a>
    <h3 class="text-sm font-semibold text-gray-900 mb-1 leading-snug min-h-[40px]">
      <a href="product.html?id=${p.id}" class="hover:text-blue-600">${p.name}</a>
    </h3>
    <div class="flex items-center gap-1 text-yellow-400 text-[10px] mb-2">${stars(p.rating)}<span class="text-gray-400 ml-1 text-xs">(${p.reviews})</span></div>
    <div class="flex items-baseline gap-2 mb-4">
      <span class="text-[#e02424] font-bold text-lg">${money(p.price)}</span>
      <span class="text-xs text-gray-400 line-through">${money(p.mrp)}</span>
    </div>
    <button onclick="addToCart('${p.id}')" class="mt-auto w-full bg-[#2563EB] text-white py-2 rounded-md font-semibold text-sm hover:bg-blue-700 transition">Add to Cart</button>
  </div>`;
}

function headerHTML() {
  const u = store.user();
  const catLinks = CATEGORIES.slice(0, 8)
    .map((c) => `<a href="products.html?cat=${c.slug}" class="hover:text-blue-600 whitespace-nowrap">${c.name}</a>`)
    .join("");
  return `
  <div class="bg-[#111827] text-[#D1D5DB] text-xs py-2 px-4 md:px-8 flex justify-between items-center">
    <div class="flex gap-3 items-center">
      <span>Free shipping on orders above \u20B9999</span><span class="text-gray-500">|</span><span>Easy 14-day returns</span>
    </div>
    <div class="hidden md:flex gap-3 items-center">
      <a href="track-order.html" class="hover:text-white">Track Order</a><span class="text-gray-500">|</span>
      <a href="contact.html" class="hover:text-white">Help Center</a><span class="text-gray-500">|</span>
      <a href="stores.html" class="hover:text-white">Store Locator</a>
    </div>
  </div>
  <header class="py-4 px-4 md:px-8 flex items-center justify-between gap-4 bg-white border-b border-gray-100 sticky top-0 z-40">
    <a href="home.html" class="flex items-center gap-2 shrink-0">
      <i class="fas fa-shopping-bag text-[#2563EB] text-3xl"></i>
      <span class="text-2xl font-bold text-[#111827] tracking-tight">TechStore</span>
    </a>
    <form onsubmit="return goSearch(event)" class="hidden lg:flex w-full max-w-2xl border border-gray-300 rounded-md overflow-hidden">
      <input id="searchInput" type="text" placeholder="Search for products, brands and more..." class="w-full px-4 py-2.5 outline-none text-sm text-gray-700">
      <button class="bg-[#2563EB] text-white px-6 hover:bg-blue-700 transition" aria-label="Search"><i class="fas fa-search"></i></button>
    </form>
    <div class="flex items-center gap-5">
      <a href="account.html" class="hidden md:flex items-center gap-2 text-sm text-gray-700 hover:text-blue-600">
        <i class="far fa-user text-xl"></i>
        <span class="leading-tight text-left">
          <span class="block text-gray-500 text-[11px]">${u ? "Hello" : "Login"}</span>
          <span class="block font-semibold">${u ? u.name.split(" ")[0] : "My Account"}</span>
        </span>
      </a>
      <a href="wishlist.html" class="relative text-gray-700 hover:text-blue-600" aria-label="Wishlist">
        <i class="far fa-heart text-2xl"></i>
        <span data-badge="wish" class="absolute -top-1.5 -right-2 bg-red-500 text-white text-[10px] font-bold h-4 w-4 rounded-full flex items-center justify-center">0</span>
      </a>
      <a href="cart.html" class="relative text-gray-700 hover:text-blue-600" aria-label="Cart">
        <i class="fas fa-shopping-cart text-2xl"></i>
        <span data-badge="cart" class="absolute -top-1.5 -right-2 bg-[#2563EB] text-white text-[10px] font-bold h-4 w-4 rounded-full flex items-center justify-center">0</span>
      </a>
    </div>
  </header>
  <nav class="bg-white border-b border-gray-200 px-4 md:px-8 py-2.5 flex gap-6 text-sm font-medium text-gray-700 overflow-x-auto no-scrollbar">
    <a href="products.html" class="hover:text-blue-600 whitespace-nowrap font-semibold">All Products</a>
    ${catLinks}
    <a href="blog.html" class="hover:text-blue-600 whitespace-nowrap">Blog</a>
  </nav>
  <form onsubmit="return goSearch(event)" class="lg:hidden px-4 py-3 bg-white border-b border-gray-100 flex gap-2">
    <input id="searchInputMobile" type="text" placeholder="Search products..." class="w-full px-3 py-2 border border-gray-300 rounded-md outline-none text-sm">
    <button class="bg-[#2563EB] text-white px-4 rounded-md text-sm">Go</button>
  </form>`;
}

function goSearch(e) {
  e.preventDefault();
  const v = (document.getElementById("searchInput")?.value || document.getElementById("searchInputMobile")?.value || "").trim();
  location.href = "products.html?q=" + encodeURIComponent(v);
  return false;
}

function footerHTML() {
  const col = (title, links) => `
    <div class="md:col-span-4 lg:col-span-2">
      <h4 class="font-bold text-[15px] mb-4">${title}</h4>
      <ul class="space-y-2.5 text-[13px] text-gray-400 font-medium">
        ${links.map(([t, h]) => `<li><a href="${h}" class="hover:text-white transition">${t}</a></li>`).join("")}
      </ul>
    </div>`;
  return `
  <footer class="bg-[#111827] text-white pt-16 pb-8 border-t-[4px] border-blue-600 mt-16">
    <div class="max-w-[1600px] mx-auto px-4 md:px-8">
      <div class="grid grid-cols-1 md:grid-cols-12 gap-8 mb-12">
        <div class="md:col-span-12 lg:col-span-4">
          <a href="home.html" class="flex items-center gap-2 mb-4 text-white">
            <i class="fas fa-shopping-bag text-blue-500 text-3xl"></i>
            <span class="text-2xl font-bold tracking-tight">TechStore</span>
          </a>
          <p class="text-gray-400 text-[13px] mb-6 leading-relaxed max-w-sm">Your one-stop destination for the latest electronics. Quality products. Smarter living.</p>
          <div class="flex gap-4 text-gray-400">
            <a href="contact.html" class="hover:text-white transition"><i class="fab fa-facebook-f text-lg"></i></a>
            <a href="contact.html" class="hover:text-white transition"><i class="fab fa-instagram text-lg"></i></a>
            <a href="contact.html" class="hover:text-white transition"><i class="fab fa-youtube text-lg"></i></a>
            <a href="contact.html" class="hover:text-white transition"><i class="fab fa-twitter text-lg"></i></a>
          </div>
        </div>
        ${col("Shop", [["All Products", "products.html"], ["New Arrivals", "products.html?tag=new"], ["Best Sellers", "products.html?tag=best"], ["Deals", "products.html?tag=sale"]])}
        ${col("Company", [["About Us", "about.html"], ["Blog", "blog.html"], ["Contact", "contact.html"], ["Store Locator", "stores.html"]])}
        ${col("Support", [["Help Center", "contact.html"], ["Track Order", "track-order.html"], ["Returns", "contact.html"], ["Warranty", "contact.html"]])}
        <div class="md:col-span-12 lg:col-span-2">
          <h4 class="font-bold text-[15px] mb-4">Newsletter</h4>
          <form onsubmit="event.preventDefault(); toast('Subscribed! Check your inbox.'); this.reset();" class="flex flex-col gap-2">
            <input required type="email" placeholder="Your email" class="px-3 py-2 rounded-md text-sm text-gray-900 outline-none">
            <button class="bg-blue-600 hover:bg-blue-700 transition text-sm font-semibold py-2 rounded-md">Subscribe</button>
          </form>
        </div>
      </div>
      <div class="border-t border-gray-800 pt-6 text-center text-gray-500 text-xs">
        &copy; ${new Date().getFullYear()} TechStore. Demo storefront - prices and stock are illustrative.
      </div>
    </div>
  </footer>`;
}

function refreshBadges() {
  document.querySelectorAll('[data-badge="cart"]').forEach((e) => (e.textContent = cartCount()));
  document.querySelectorAll('[data-badge="wish"]').forEach((e) => (e.textContent = store.wishlist().length));
}

function mountChrome() {
  const h = document.getElementById("site-header");
  const f = document.getElementById("site-footer");
  if (h) h.innerHTML = headerHTML();
  if (f) f.innerHTML = footerHTML();
  refreshBadges();
  const q = new URLSearchParams(location.search).get("q");
  const si = document.getElementById("searchInput");
  if (si && q) si.value = q;
}

document.addEventListener("DOMContentLoaded", mountChrome);
