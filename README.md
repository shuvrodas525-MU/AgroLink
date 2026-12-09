# AgroLink

A web-based agricultural marketplace that connects farmers directly with buyers, reducing dependence on middlemen and ensuring fair prices and verified product quality.

Developed for **CSE 300/323**, Metropolitan University, Sylhet.

## Features

- **Role-based access:** Farmer, Buyer, Admin and Logistics Agent, each with a dedicated dashboard
- **Product management:** farmers list products with price, stock and images
- **Quality verification:** admin reviews and grades every product before it appears in the marketplace
- **Marketplace:** search and filter by name, category, location and price
- **Cart and checkout:** automatic order splitting when a cart contains products from multiple farmers
- **Payments:** Cash on Delivery and simulated online payment (bKash, Nagad, Rocket, Bank)
- **Order tracking:** seven-stage tracker from order placement to delivery
- **Logistics:** delivery assignment and status updates by logistics agents
- **Commission model:** 5% platform commission on product value with farmer payout records
- **Reviews, favorites, notifications and profile photos**
- **Reports:** sales, order status, top products, top farmers and platform earnings

## Tech Stack

| Layer | Technology |
|---|---|
| Frontend | HTML5, CSS3, Bootstrap 5.3, JavaScript |
| Backend | PHP (core, mysqli) |
| Database | MySQL |
| Server | Apache (XAMPP) |

## Security

- Passwords stored with `password_hash`
- Prepared statements for every database query
- Role checks and ownership checks on every page
- Database transactions with row locking during checkout
- Output escaped with `htmlspecialchars`

## Installation

1. Install [XAMPP](https://www.apachefriends.org/) and start **Apache** and **MySQL**.
2. Copy the `AgroLink` folder into `C:\xampp\htdocs\`.
3. Open `http://localhost/phpmyadmin`, create a database named `agrolink` and import `agrolink.sql`.
4. Check the database settings in `config/db.php`.
5. Open `http://localhost/AgroLink/` in the browser.

## Note

This is an academic prototype. Online payments are simulated and no real money is processed.

## Authors

- **Shuvro Das** (241-115-135)
- **Manosh Paul** (241-115-106)
