<?php

function cineplex_checkout_prepare_order(mysqli $conexion, array $items): array
{
    if (!$items || count($items) > 100) {
        throw new InvalidArgumentException('El pedido está vacío o contiene demasiados artículos.');
    }

    $lines = [];
    $subtotalCents = 0;
    $requestedSeats = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Hay un artículo inválido en el pedido.');
        }

        if (($item['tipo'] ?? '') === 'Entrada') {
            $showId = filter_var($item['showtimeId'] ?? null, FILTER_VALIDATE_INT);
            $rawSeats = $item['butacas'] ?? null;
            if ($showId === false || $showId === null || $showId < 1) {
                throw new InvalidArgumentException('Una entrada no tiene una función válida. Vuelve a elegir la película y el horario.');
            }
            if (!is_array($rawSeats) || count($rawSeats) < 1 || count($rawSeats) > 8) {
                throw new InvalidArgumentException('Selecciona entre 1 y 8 butacas para cada entrada.');
            }

            $seats = array_values(array_unique(array_filter($rawSeats, static function ($seat): bool {
                return is_string($seat) && preg_match('/^[A-D](?:[1-9]|10)$/', $seat) === 1;
            })));
            if (!$seats || count($seats) !== count($rawSeats)) {
                throw new InvalidArgumentException('Una o más butacas no son válidas.');
            }

            $stmt = mysqli_prepare(
                $conexion,
                "SELECT f.id, f.pelicula_slug, f.fecha, f.hora, f.tipo, f.sala, p.nombre,
                        CASE f.tipo WHEN 'normal' THEN p.precio_normal WHEN 'vip' THEN p.precio_vip
                             ELSE p.precio_4d END AS precio, p.imagen_url
                 FROM funciones f JOIN peliculas p ON p.slug = f.pelicula_slug
                 JOIN cartelera c ON c.pelicula_slug = p.slug AND c.estado = 'activa'
                 WHERE f.id = ? AND f.estado = 'activa' AND p.estado = 'activa'
                   AND f.fecha >= CURDATE() LIMIT 1"
            );
            mysqli_stmt_bind_param($stmt, 'i', $showId);
            mysqli_stmt_execute($stmt);
            $show = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
            mysqli_stmt_close($stmt);
            if (!$show) {
                throw new InvalidArgumentException('La función seleccionada ya no está disponible.');
            }

            foreach ($seats as $seat) {
                $seatKey = $showId . ':' . $seat;
                if (isset($requestedSeats[$seatKey])) {
                    throw new InvalidArgumentException('El pedido contiene una butaca repetida.');
                }
                $requestedSeats[$seatKey] = true;

                $seatStmt = mysqli_prepare(
                    $conexion,
                    'SELECT 1 FROM boletos WHERE funcion_id = ? AND asiento = ? LIMIT 1'
                );
                mysqli_stmt_bind_param($seatStmt, 'is', $showId, $seat);
                mysqli_stmt_execute($seatStmt);
                $seatResult = mysqli_stmt_get_result($seatStmt);
                $seatIsBooked = mysqli_fetch_row($seatResult) !== null;
                mysqli_stmt_close($seatStmt);
                if ($seatIsBooked) {
                    throw new InvalidArgumentException('Una de las butacas seleccionadas ya no está disponible.');
                }
            }

            $quantity = count($seats);
            $unitPriceCents = (int) round((float) $show['precio'] * 100);
            $lineTotalCents = $unitPriceCents * $quantity;
            $lines[] = [
                'tipo' => 'entrada',
                'pelicula_slug' => $show['pelicula_slug'],
                'nombre_pelicula' => $show['nombre'],
                'funcion_id' => (int) $show['id'],
                'fecha_funcion' => $show['fecha'],
                'hora_funcion' => $show['hora'],
                'tipo_funcion' => $show['tipo'],
                'sala' => $show['sala'],
                'imagen_url' => $show['imagen_url'],
                'cantidad' => $quantity,
                'precio_unitario' => $unitPriceCents / 100,
                'total' => $lineTotalCents / 100,
                'asientos' => $seats,
            ];
            $subtotalCents += $lineTotalCents;
            continue;
        }

        if (($item['tipo'] ?? '') !== 'Snack') {
            throw new InvalidArgumentException('Hay un artículo inválido en el pedido.');
        }

        $productId = filter_var($item['productId'] ?? null, FILTER_VALIDATE_INT);
        $productCode = $item['productCode'] ?? null;
        $hasProductId = $productId !== false && $productId !== null && $productId > 0;
        $hasProductCode = is_string($productCode)
            && preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $productCode) === 1;
        $quantity = filter_var($item['cantidad'] ?? null, FILTER_VALIDATE_INT);
        if ((!$hasProductId && !$hasProductCode) || $quantity === false || $quantity === null || $quantity < 1 || $quantity > 50) {
            throw new InvalidArgumentException('Hay un producto o cantidad inválida.');
        }

        if ($hasProductId) {
            $stmt = mysqli_prepare(
                $conexion,
                'SELECT id, nombre, precio FROM snacks WHERE id = ? AND activo = 1 LIMIT 1'
            );
            mysqli_stmt_bind_param($stmt, 'i', $productId);
        } else {
            $stmt = mysqli_prepare(
                $conexion,
                'SELECT id, nombre, precio FROM snacks WHERE codigo = ? AND activo = 1 LIMIT 1'
            );
            mysqli_stmt_bind_param($stmt, 's', $productCode);
        }
        mysqli_stmt_execute($stmt);
        $product = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$product) {
            throw new InvalidArgumentException('Un producto ya no está disponible.');
        }

        $unitPriceCents = (int) round((float) $product['precio'] * 100);
        $lineTotalCents = $unitPriceCents * $quantity;
        $lines[] = [
            'tipo' => 'snack',
            'snack_id' => (int) $product['id'],
            'nombre_snack' => $product['nombre'],
            'cantidad' => $quantity,
            'precio_unitario' => $unitPriceCents / 100,
            'total' => $lineTotalCents / 100,
        ];
        $subtotalCents += $lineTotalCents;
    }

    if (!$lines) {
        throw new InvalidArgumentException('El pedido está vacío.');
    }

    $feeCents = 50;
    $totalCents = $subtotalCents + $feeCents;

    return [
        'lines' => $lines,
        'subtotal' => $subtotalCents / 100,
        'fee' => $feeCents / 100,
        'total' => $totalCents / 100,
        'total_value' => number_format($totalCents / 100, 2, '.', ''),
    ];
}

function cineplex_checkout_store_paid_order(
    mysqli $conexion,
    int $userId,
    array $preparedOrder,
    string $paypalOrderId,
    string $paypalCaptureId
): array {
    $code = 'CPX-' . strtoupper(bin2hex(random_bytes(6)));
    $subtotal = (float) $preparedOrder['subtotal'];
    $fee = (float) $preparedOrder['fee'];
    $total = (float) $preparedOrder['total'];
    $createdTickets = [];
    $transactionStarted = false;

    try {
        mysqli_begin_transaction($conexion);
        $transactionStarted = true;

        $stmt = mysqli_prepare(
            $conexion,
            "INSERT INTO pedidos (codigo, usuario_id, metodo_pago, estado, subtotal, tarifa, total)
             VALUES (?, ?, 'paypal', 'pagado', ?, ?, ?)"
        );
        mysqli_stmt_bind_param($stmt, 'siddd', $code, $userId, $subtotal, $fee, $total);
        mysqli_stmt_execute($stmt);
        $orderId = (int) mysqli_insert_id($conexion);
        mysqli_stmt_close($stmt);

        foreach ($preparedOrder['lines'] as $line) {
            if ($line['tipo'] === 'entrada') {
                $stmt = mysqli_prepare(
                    $conexion,
                    'INSERT INTO info_pedidos_peliculas
                     (pedido_id, pelicula_slug, nombre_pelicula, funcion_id, fecha_funcion, hora_funcion,
                      tipo_funcion, sala, imagen_url, cantidad, precio_unitario, total)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                mysqli_stmt_bind_param(
                    $stmt,
                    'ississsssidd',
                    $orderId,
                    $line['pelicula_slug'],
                    $line['nombre_pelicula'],
                    $line['funcion_id'],
                    $line['fecha_funcion'],
                    $line['hora_funcion'],
                    $line['tipo_funcion'],
                    $line['sala'],
                    $line['imagen_url'],
                    $line['cantidad'],
                    $line['precio_unitario'],
                    $line['total']
                );
                mysqli_stmt_execute($stmt);
                $movieDetailId = (int) mysqli_insert_id($conexion);
                mysqli_stmt_close($stmt);

                $pdfUrl = 'pedido_pdf.php?codigo=' . rawurlencode($code);
                foreach ($line['asientos'] as $seat) {
                    $ticketCode = 'TKT-' . strtoupper(bin2hex(random_bytes(8)));
                    $ticketStmt = mysqli_prepare(
                        $conexion,
                        "INSERT INTO boletos
                         (pedido_pelicula_id, funcion_id, asiento, codigo, estado, pdf_url)
                         VALUES (?, ?, ?, ?, 'activo', ?)"
                    );
                    mysqli_stmt_bind_param(
                        $ticketStmt,
                        'iisss',
                        $movieDetailId,
                        $line['funcion_id'],
                        $seat,
                        $ticketCode,
                        $pdfUrl
                    );
                    mysqli_stmt_execute($ticketStmt);
                    mysqli_stmt_close($ticketStmt);
                    $createdTickets[] = [
                        'funcion_id' => (int) $line['funcion_id'],
                        'asiento' => $seat,
                        'codigo' => $ticketCode,
                        'pdf_url' => $pdfUrl,
                    ];
                }
                continue;
            }

            $stmt = mysqli_prepare(
                $conexion,
                'INSERT INTO info_pedidos_snaks
                 (pedido_id, snack_id, nombre_snack, cantidad, precio_unitario, total)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            mysqli_stmt_bind_param(
                $stmt,
                'iisidd',
                $orderId,
                $line['snack_id'],
                $line['nombre_snack'],
                $line['cantidad'],
                $line['precio_unitario'],
                $line['total']
            );
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }

        $description = 'Pedido pagado con PayPal ' . $code;
        $movementStmt = mysqli_prepare(
            $conexion,
            "INSERT INTO movimientos (usuario_id, pedido_id, tipo, descripcion, monto)
             VALUES (?, ?, 'pedido_paypal', ?, ?)"
        );
        mysqli_stmt_bind_param($movementStmt, 'iisd', $userId, $orderId, $description, $total);
        mysqli_stmt_execute($movementStmt);
        mysqli_stmt_close($movementStmt);

        $detail = json_encode(
            [
                'pedido_codigo' => $code,
                'paypal_order_id' => $paypalOrderId,
                'cantidad_entradas' => array_sum(array_map(
                    static fn(array $line): int => $line['tipo'] === 'entrada' ? (int) $line['cantidad'] : 0,
                    $preparedOrder['lines']
                )),
                'cantidad_snacks' => array_sum(array_map(
                    static fn(array $line): int => $line['tipo'] === 'snack' ? (int) $line['cantidad'] : 0,
                    $preparedOrder['lines']
                )),
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if (!is_string($detail)) {
            throw new RuntimeException('No se pudo preparar el comprobante del pago.');
        }

        $saleStmt = mysqli_prepare(
            $conexion,
            'INSERT INTO ventas (codigo_transaccion, usuario_id, metodo_pago, total_usd, detalle_compra)
             VALUES (?, ?, \'paypal\', ?, ?)'
        );
        mysqli_stmt_bind_param($saleStmt, 'sids', $paypalCaptureId, $userId, $total, $detail);
        mysqli_stmt_execute($saleStmt);
        mysqli_stmt_close($saleStmt);

        mysqli_commit($conexion);
        $transactionStarted = false;

        return [
            'codigo' => $code,
            'estado' => 'pagado',
            'subtotal' => $subtotal,
            'tarifa' => $fee,
            'total' => $total,
            'boletos' => $createdTickets,
        ];
    } catch (Throwable $e) {
        if ($transactionStarted) {
            mysqli_rollback($conexion);
        }
        throw $e;
    }
}
