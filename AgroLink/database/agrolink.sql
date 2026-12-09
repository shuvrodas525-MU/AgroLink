-- =====================================================
-- AgroLink Database Schema
-- NOTE: Already executed in phpMyAdmin. Kept here for documentation.
-- Do NOT run this file again on the same database.
-- =====================================================

CREATE DATABASE agrolink
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE agrolink;

-- 1) USERS: farmer, buyer, logistics, admin (guests have no account)
CREATE TABLE users (
    user_id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name      VARCHAR(100) NOT NULL,
    email          VARCHAR(150) NOT NULL UNIQUE,
    phone          VARCHAR(20)  NULL,
    password_hash  VARCHAR(255) NOT NULL,
    role           ENUM('farmer','buyer','logistics','admin') NOT NULL,
    business_name  VARCHAR(120) NULL,
    address        VARCHAR(255) NULL,
    profile_image  VARCHAR(255) NULL,
    status         ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2) CATEGORIES
CREATE TABLE categories (
    category_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_name  VARCHAR(60) NOT NULL UNIQUE,
    description    VARCHAR(255) NULL
) ENGINE=InnoDB;

INSERT INTO categories (category_name, description) VALUES
('Vegetables',   'Fresh vegetables'),
('Fruits',       'Seasonal and fresh fruits'),
('Grains',       'Rice, wheat, pulses and other grains'),
('Fish & Meat',  'Fresh fish and meat'),
('Dairy & Eggs', 'Milk, dairy products and eggs'),
('Spices',       'Chili, turmeric, onion and other spices'),
('Other',        'Other agricultural products');

-- 3) PRODUCTS: farmer listings
CREATE TABLE products (
    product_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    farmer_id      INT UNSIGNED NOT NULL,
    category_id    INT UNSIGNED NOT NULL,
    name           VARCHAR(120) NOT NULL,
    description    TEXT NULL,
    price          DECIMAL(10,2) NOT NULL,
    quantity       DECIMAL(10,2) NOT NULL DEFAULT 0,
    unit           VARCHAR(20) NOT NULL DEFAULT 'kg',
    min_order_qty  DECIMAL(10,2) NOT NULL DEFAULT 1,
    location       VARCHAR(100) NOT NULL,
    image_path     VARCHAR(255) NULL,
    is_active      TINYINT(1) NOT NULL DEFAULT 1,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_products_farmer
        FOREIGN KEY (farmer_id)   REFERENCES users(user_id),
    CONSTRAINT fk_products_category
        FOREIGN KEY (category_id) REFERENCES categories(category_id),
    CONSTRAINT chk_products_price CHECK (price >= 0),
    CONSTRAINT chk_products_qty   CHECK (quantity >= 0)
) ENGINE=InnoDB;

-- 4) QUALITY RECORDS: one quality record per product
CREATE TABLE quality_records (
    quality_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id   INT UNSIGNED NOT NULL UNIQUE,
    verifier_id  INT UNSIGNED NULL,
    status       ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
    grade        VARCHAR(10)  NULL,
    notes        VARCHAR(255) NULL,
    verified_at  DATETIME NULL,
    CONSTRAINT fk_quality_product
        FOREIGN KEY (product_id)  REFERENCES products(product_id),
    CONSTRAINT fk_quality_verifier
        FOREIGN KEY (verifier_id) REFERENCES users(user_id)
) ENGINE=InnoDB;

-- 5a) FARMER PAYOUTS: money AgroLink sends to a farmer
--     for delivered orders (product value - 5% commission)
CREATE TABLE farmer_payouts (
    payout_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    farmer_id    INT UNSIGNED NOT NULL,
    amount       DECIMAL(10,2) NOT NULL,
    orders_count INT UNSIGNED NOT NULL,
    method       ENUM('bkash','nagad','bank','cash') NOT NULL,
    reference    VARCHAR(100) NULL,
    paid_by      INT UNSIGNED NOT NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (farmer_id) REFERENCES users(user_id),
    FOREIGN KEY (paid_by)   REFERENCES users(user_id)
) ENGINE=InnoDB;

-- 5) ORDERS: one order = one buyer + one farmer
--    total_amount      = sum of item subtotals + delivery_fee
--    commission_amount = AgroLink's 5% of the item subtotals
--    payout_id         = set when the farmer has been paid for this order
CREATE TABLE orders (
    order_id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    buyer_id         INT UNSIGNED NOT NULL,
    farmer_id        INT UNSIGNED NOT NULL,
    delivery_address VARCHAR(255) NOT NULL,
    contact_phone    VARCHAR(20)  NOT NULL,
    delivery_fee     DECIMAL(10,2) NOT NULL DEFAULT 0,
    commission_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    payout_id        INT UNSIGNED NULL,
    total_amount     DECIMAL(10,2) NOT NULL,
    order_status     ENUM('pending','accepted','preparing','ready_for_pickup',
                          'picked_up','in_transit','delivered',
                          'rejected','cancelled') NOT NULL DEFAULT 'pending',
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                     ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_orders_buyer
        FOREIGN KEY (buyer_id)  REFERENCES users(user_id),
    CONSTRAINT fk_orders_farmer
        FOREIGN KEY (farmer_id) REFERENCES users(user_id),
    CONSTRAINT fk_orders_payout
        FOREIGN KEY (payout_id) REFERENCES farmer_payouts(payout_id),
    CONSTRAINT chk_orders_total CHECK (total_amount >= 0)
) ENGINE=InnoDB;

-- 6) ORDER ITEMS: products inside an order (unit price is saved at order time)
CREATE TABLE order_items (
    order_item_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id      INT UNSIGNED NOT NULL,
    product_id    INT UNSIGNED NOT NULL,
    quantity      DECIMAL(10,2) NOT NULL,
    unit_price    DECIMAL(10,2) NOT NULL,
    subtotal      DECIMAL(10,2) NOT NULL,
    CONSTRAINT fk_items_order
        FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
    CONSTRAINT fk_items_product
        FOREIGN KEY (product_id) REFERENCES products(product_id),
    CONSTRAINT chk_items_qty CHECK (quantity > 0)
) ENGINE=InnoDB;

-- 7) ORDER STATUS HISTORY: timestamps for the order tracker
CREATE TABLE order_status_history (
    history_id  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    INT UNSIGNED NOT NULL,
    status      VARCHAR(30)  NOT NULL,
    changed_by  INT UNSIGNED NULL,
    changed_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_history_order
        FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
    CONSTRAINT fk_history_user
        FOREIGN KEY (changed_by) REFERENCES users(user_id)
) ENGINE=InnoDB;

-- 8) DELIVERIES: one delivery record per order
CREATE TABLE deliveries (
    delivery_id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id          INT UNSIGNED NOT NULL UNIQUE,
    logistics_user_id INT UNSIGNED NULL,
    delivery_status   ENUM('unassigned','assigned','picked_up',
                           'in_transit','delivered') NOT NULL DEFAULT 'unassigned',
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                      ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_delivery_order
        FOREIGN KEY (order_id)          REFERENCES orders(order_id),
    CONSTRAINT fk_delivery_logistics
        FOREIGN KEY (logistics_user_id) REFERENCES users(user_id)
) ENGINE=InnoDB;

-- 9) PAYMENTS: COD or demo (simulated) payment record. No real payment.
CREATE TABLE payments (
    payment_id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id              INT UNSIGNED NOT NULL UNIQUE,
    method                ENUM('cod','demo_online') NOT NULL,
    amount                DECIMAL(10,2) NOT NULL,
    payment_status        ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
    transaction_reference VARCHAR(60) NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payment_order
        FOREIGN KEY (order_id) REFERENCES orders(order_id)
) ENGINE=InnoDB;

-- 10) REVIEWS: product rating (1-5) for a delivered order
CREATE TABLE reviews (
    review_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id    INT UNSIGNED NOT NULL,
    buyer_id    INT UNSIGNED NOT NULL,
    product_id  INT UNSIGNED NOT NULL,
    rating      TINYINT UNSIGNED NOT NULL,
    comment     TEXT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reviews_order
        FOREIGN KEY (order_id)   REFERENCES orders(order_id),
    CONSTRAINT fk_reviews_buyer
        FOREIGN KEY (buyer_id)   REFERENCES users(user_id),
    CONSTRAINT fk_reviews_product
        FOREIGN KEY (product_id) REFERENCES products(product_id),
    CONSTRAINT chk_reviews_rating CHECK (rating BETWEEN 1 AND 5),
    CONSTRAINT uq_review_once UNIQUE (order_id, product_id)
) ENGINE=InnoDB;
-- =====================================================
-- Additional tables (added after the first version)
-- 11) FAVORITES: products a buyer has saved
-- 12) NOTIFICATIONS: short messages for a user, with a link
-- (13) farmer_payouts is defined above, before orders,
--      because orders.payout_id refers to it
-- =====================================================

CREATE TABLE favorites (
    favorite_id  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    buyer_id     INT UNSIGNED NOT NULL,
    product_id   INT UNSIGNED NOT NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_favorites_buyer
        FOREIGN KEY (buyer_id)   REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_favorites_product
        FOREIGN KEY (product_id) REFERENCES products(product_id) ON DELETE CASCADE,
    CONSTRAINT uq_favorite_once UNIQUE (buyer_id, product_id)
) ENGINE=InnoDB;

CREATE TABLE notifications (
    notification_id  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id          INT UNSIGNED NOT NULL,
    message          VARCHAR(255) NOT NULL,
    link             VARCHAR(255) NULL,
    is_read          TINYINT(1) NOT NULL DEFAULT 0,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    INDEX idx_notifications_user (user_id, is_read, created_at)
) ENGINE=InnoDB;
