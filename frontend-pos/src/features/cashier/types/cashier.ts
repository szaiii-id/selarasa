export interface Product {
  id: number;
  name: string;
  price: number;
  category: string;
  stock: number;
}

export interface CartItem {
  id: number;
  name: string;
  price: number;
  qty: number;
}
