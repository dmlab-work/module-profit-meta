# Changelog

## 0.0.1
- Sends the profit of an order to a Meta dataset through the Conversions API, as the event `OrderProfit`.
- Finds the visitor by `_fbc`, `fbclid` or `_fbp`; hashed email, hashed phone and IP address are optional and off by default.
- Never sends orders of visitors who refused `ad_storage`, `ad_user_data` or `ad_personalization`.
- Settings per website, encrypted access token, connection test without an event, test mode with the event `OrderProfitTest`.
