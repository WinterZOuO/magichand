# API

Convention verified in AVideo v29.10.0 (`plugin/API/API.php`, methods `get()` / `set()`):

* A plugin exposes endpoints as **static methods** `API_get_<name>($parameters)` /
  `API_set_<name>($parameters)` on its main class.
* They are reached at
  `GET  <site>/plugin/API/get.json.php?APIPlugin=MagicBusiness&APIName=<name>` and
  `POST <site>/plugin/API/set.json.php?APIPlugin=MagicBusiness&APIName=<name>`
  (the `API` plugin must be enabled; the target plugin must be enabled).
* Authentication is done by the API plugin before dispatch: `user`/`pass` parameters, an
  existing session cookie or a valid `APISecret`. **Authorization is the endpoint's job**:
  always check `User::isAdmin()` / ownership inside the method.

Phase 0 endpoint: `API_get_status` (public liveness, details for admins only), implemented in
`MagicBusiness.php` and `Services/StatusService.php`.
