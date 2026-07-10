-- Таблицы для арендных трансферов

CREATE TABLE IF NOT EXISTS transfer_loan_listings (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  player_id INT UNSIGNED NOT NULL,
  lender_user_id INT UNSIGNED NOT NULL,
  lender_club_id INT UNSIGNED NOT NULL,
  start_price INT NOT NULL DEFAULT 0,
  current_bid INT NOT NULL DEFAULT 0,
  current_bidder_user_id INT UNSIGNED NULL,
  current_bidder_club_id INT UNSIGNED NULL,
  selected_bid_id INT UNSIGNED NULL,
  transfer_window_id INT UNSIGNED NOT NULL,
  status ENUM('active','completed','cancelled','expired') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  loan_end_window_id INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_loan_listings_player (player_id),
  KEY idx_loan_listings_window (transfer_window_id),
  KEY idx_loan_listings_status (status),
  KEY idx_loan_listings_lender_club (lender_club_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS transfer_loan_bids (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  listing_id INT UNSIGNED NOT NULL,
  bidder_user_id INT UNSIGNED NOT NULL,
  bidder_club_id INT UNSIGNED NOT NULL,
  bid_amount INT NOT NULL,
  bid_time DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_loan_bids_listing (listing_id),
  KEY idx_loan_bids_bidder (bidder_club_id),
  KEY idx_loan_bids_amount_time (listing_id, bid_amount, bid_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS transfer_loans (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  listing_id INT UNSIGNED NOT NULL,
  player_id INT UNSIGNED NOT NULL,
  lender_club_id INT UNSIGNED NOT NULL,
  borrower_club_id INT UNSIGNED NOT NULL,
  compensation INT NOT NULL DEFAULT 0,
  start_window_id INT UNSIGNED NOT NULL,
  end_window_id INT UNSIGNED NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  status ENUM('active','finished') NOT NULL DEFAULT 'active',
  PRIMARY KEY (id),
  KEY idx_transfer_loans_player (player_id),
  KEY idx_transfer_loans_status (status),
  KEY idx_transfer_loans_end_window (end_window_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
