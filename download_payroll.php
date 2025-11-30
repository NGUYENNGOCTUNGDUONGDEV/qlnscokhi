<?php
// download_payroll.php - PHIÊN BẢN TP.HCM (FINAL: SĐT MỚI + WATERMARK + CHỮ KÝ TỰ ĐỘNG)
session_start();
date_default_timezone_set('Asia/Ho_Chi_Minh');
require_once "inc/auth.php";
require_once "inc/db.php";

check_login();

$id = $_GET['id'] ?? 0;

// 1. TRUY VẤN DỮ LIỆU
$sql = "
    SELECT p.*, 
           e.full_name, e.employee_code, e.department_id,
           d.name AS department_name, 
           pos.title AS position_title
    FROM payrolls p
    JOIN employees e ON p.employee_id = e.id
    LEFT JOIN departments d ON e.department_id = d.id
    LEFT JOIN positions pos ON e.position_id = pos.id
    WHERE p.id = ?
";
$stmt = $pdo->prepare($sql);
$stmt->execute([$id]);
$payroll = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$payroll) die("Không tìm thấy bảng lương!");
if ($_SESSION['role'] == 'employee' && $payroll['employee_id'] != $_SESSION['employee_id']) {
    die("Không có quyền truy cập!");
}

$emp_id = $payroll['employee_id'];
$start_date = $payroll['period_from'];
$end_date = $payroll['period_to'];

// 2. LẤY LƯƠNG CƠ BẢN
$stmtContract = $pdo->prepare("SELECT salary_base FROM contracts WHERE employee_id = ? AND status = 'active' ORDER BY start_date DESC LIMIT 1");
$stmtContract->execute([$emp_id]);
$contract = $stmtContract->fetch(PDO::FETCH_ASSOC);
$base_salary = $contract['salary_base'] ?? 0;

// 3. LẤY DỮ LIỆU CHẤM CÔNG & OT
$stmtAtt = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE employee_id = ? AND status = 'present' AND date BETWEEN ? AND ?");
$stmtAtt->execute([$emp_id, $start_date, $end_date]);
$work_days = $stmtAtt->fetchColumn();

$stmtOT = $pdo->prepare("SELECT SUM(overtime_hours) FROM reports WHERE employee_id = ? AND date BETWEEN ? AND ?");
$stmtOT->execute([$emp_id, $start_date, $end_date]);
$ot_hours = $stmtOT->fetchColumn() ?: 0;

$stmtAction = $pdo->prepare("SELECT type, amount, title FROM hr_actions WHERE employee_id = ? AND date BETWEEN ? AND ?");
$stmtAction->execute([$emp_id, $start_date, $end_date]);
$actions = $stmtAction->fetchAll(PDO::FETCH_ASSOC);

$total_reward = 0;
$total_discipline = 0;
$reward_list = [];
$discipline_list = [];

foreach ($actions as $act) {
    if ($act['type'] == 'reward') {
        $total_reward += $act['amount'];
        $reward_list[] = $act['title'];
    } else {
        $total_discipline += $act['amount'];
        $discipline_list[] = $act['title'];
    }
}

// 4. TÍNH TOÁN
$standard_days = 26;
$salary_per_day = ($base_salary > 0) ? ($base_salary / $standard_days) : 0;
$salary_actual_work = $salary_per_day * $work_days;

$bhxh = $base_salary * 0.08;
$bhyt = $base_salary * 0.015;
$bhtn = $base_salary * 0.01;
$total_insurance = $bhxh + $bhyt + $bhtn;

$stored_gross = $payroll['gross_salary'];
$stored_net = $payroll['net_salary'];
$other_income = $stored_gross - ($salary_actual_work + $total_reward);

$filename = "PhieuLuong_" . $payroll['employee_code'] . "_" . date('m_Y', strtotime($end_date)) . ".pdf";
?>

<!DOCTYPE html>
<html lang="vi">

<head>
    <meta charset="UTF-8">
    <title>Phiếu lương - <?= htmlspecialchars($payroll['full_name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Great+Vibes&display=swap" rel="stylesheet">

    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <style>
    body {
        background: #e9ecef;
        font-family: 'Times New Roman', serif;
        font-size: 13px;
        color: #000;
    }

    .container {
        max-width: 800px;
        margin-top: 10px;
        margin-bottom: 30px;
    }

    #invoice-content {
        background: white;
        padding: 15px 30px;
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
        position: relative;
        overflow: hidden;
    }

    /* WATERMARK */
    .watermark {
        position: absolute;
        top: 50%;
        left: 50%;
        transform: translate(-50%, -50%);
        width: 60%;
        opacity: 0.08;
        /* Mờ đi một chút nữa cho dễ đọc chữ */
        z-index: 0;
        pointer-events: none;
    }

    .content-layer {
        position: relative;
        z-index: 1;
    }

    .company-name {
        font-weight: bold;
        font-size: 18px;
        text-transform: uppercase;
        color: #0d6efd;
        margin-bottom: 0;
    }

    .invoice-header {
        text-align: center;
        margin-top: 10px;
        margin-bottom: 20px;
        border-bottom: 2px solid #333;
        padding-bottom: 10px;
    }

    .invoice-title {
        font-size: 24px;
        font-weight: bold;
        text-transform: uppercase;
        margin-bottom: 0;
    }

    .table-salary th,
    .table-salary td {
        padding: 5px 10px;
        vertical-align: middle;
    }

    .table-salary th {
        background-color: #f8f9fa;
        text-align: center;
        font-weight: bold;
        border-bottom: 2px solid #dee2e6;
    }

    .group-row {
        background-color: #e9ecef;
        font-weight: bold;
        font-style: italic;
    }

    .total-gross {
        font-weight: bold;
        color: #0d6efd;
    }

    .total-net {
        font-weight: bold;
        font-size: 16px;
        color: #198754;
        background-color: #d1e7dd;
    }

    .signature-section {
        margin-top: 20px;
        page-break-inside: avoid;
    }

    /* STYLE CHO CHỮ KÝ MÔ PHỎNG */
    .fake-signature {
        font-family: 'Great Vibes', cursive;
        font-size: 24px;
        color: #000;
        /* Màu chữ ký đen hoặc xanh */
        display: block;
        margin-top: 15px;
        margin-bottom: 5px;
        transform: rotate(-5deg);
        /* Nghiêng nhẹ cho giống thật */
    }

    .no-print {}
    </style>
</head>

<body>

    <div class="container">
        <div class="d-flex justify-content-between mb-2 no-print">
            <a href="javascript:history.back()" class="btn btn-secondary btn-sm"><i class="bi bi-arrow-left"></i> Quay
                lại</a>
            <button id="downloadBtn" class="btn btn-primary btn-sm"><i class="bi bi-download"></i> Tải PDF</button>
        </div>

        <div id="invoice-content">
            <img src="assets/img/logo.png" class="watermark" alt="Watermark">

            <div class="content-layer">
                <div class="row align-items-center">
                    <div class="col-2 text-center">
                        <img src="assets/img/logo.png" style="width: 70px;">
                    </div>
                    <div class="col-10">
                        <div class="company-name">CÔNG TY TNHH CƠ KHÍ Ý TƯỞNG</div>
                        <div class="small text-muted">
                            <strong>Trụ sở:</strong> 608 Lê Hồng Phong, P. Tân Bình, TP.HCM<br>
                            <strong>MST:</strong> 0312345678 | <strong>Hotline:</strong> 0903.394.056
                        </div>
                    </div>
                </div>

                <div class="invoice-header">
                    <div class="invoice-title">PHIẾU LƯƠNG</div>
                    <div>Kỳ: Tháng <?= date('m/Y', strtotime($end_date)) ?></div>
                    <small class="fst-italic">(Ngày in: <?= date('d/m/Y') ?>)</small>
                </div>

                <div class="row mb-3">
                    <div class="col-6">
                        <table class="table table-borderless table-sm mb-0">
                            <tr>
                                <td style="width: 90px;">Họ tên:</td>
                                <td><strong><?= htmlspecialchars($payroll['full_name']) ?></strong></td>
                            </tr>
                            <tr>
                                <td>Mã NV:</td>
                                <td><?= htmlspecialchars($payroll['employee_code']) ?></td>
                            </tr>
                            <tr>
                                <td>Phòng ban:</td>
                                <td><?= htmlspecialchars($payroll['department_name']) ?></td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-6">
                        <table class="table table-borderless table-sm mb-0">
                            <tr>
                                <td style="width: 100px;">Chức vụ:</td>
                                <td><?= htmlspecialchars($payroll['position_title']) ?></td>
                            </tr>
                            <tr>
                                <td>Lương HĐ:</td>
                                <td><strong><?= number_format($base_salary, 0, ',', '.') ?> VNĐ</strong></td>
                            </tr>
                            <tr>
                                <td>Ngày công:</td>
                                <td><?= $work_days ?> / <?= $standard_days ?> ngày</td>
                            </tr>
                        </table>
                    </div>
                </div>

                <table class="table table-bordered table-salary mb-2">
                    <thead>
                        <tr>
                            <th style="width: 40px;">STT</th>
                            <th>Nội dung</th>
                            <th style="width: 140px;">Chi tiết</th>
                            <th style="width: 140px;" class="text-end">Thành tiền</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="group-row">
                            <td colspan="4">I. CÁC KHOẢN THU NHẬP</td>
                        </tr>
                        <tr>
                            <td class="text-center">1</td>
                            <td>Lương ngày công</td>
                            <td class="text-center"><?= $work_days ?> ngày</td>
                            <td class="text-end"><?= number_format($salary_actual_work, 0, ',', '.') ?></td>
                        </tr>
                        <tr>
                            <td class="text-center">2</td>
                            <td>Phụ cấp / Thưởng
                                <?php if($reward_list) echo "<br><small class='text-success'>(" . implode(', ', $reward_list) . ")</small>"; ?>
                            </td>
                            <td class="text-center">-</td>
                            <td class="text-end"><?= number_format($total_reward, 0, ',', '.') ?></td>
                        </tr>
                        <?php if($other_income != 0): ?>
                        <tr>
                            <td class="text-center">3</td>
                            <td>OT / Khác</td>
                            <td class="text-center"><?= $ot_hours ?>h OT</td>
                            <td class="text-end"><?= number_format($other_income, 0, ',', '.') ?></td>
                        </tr>
                        <?php endif; ?>
                        <tr>
                            <td colspan="3" class="text-end total-gross">TỔNG THU NHẬP:</td>
                            <td class="text-end total-gross"><?= number_format($stored_gross, 0, ',', '.') ?></td>
                        </tr>

                        <tr class="group-row">
                            <td colspan="4">II. CÁC KHOẢN KHẤU TRỪ</td>
                        </tr>
                        <tr>
                            <td class="text-center">1</td>
                            <td>BHXH (8%)</td>
                            <td class="text-center">8%</td>
                            <td class="text-end text-danger"><?= number_format($bhxh, 0, ',', '.') ?></td>
                        </tr>
                        <tr>
                            <td class="text-center">2</td>
                            <td>BHYT (1.5%)</td>
                            <td class="text-center">1.5%</td>
                            <td class="text-end text-danger"><?= number_format($bhyt, 0, ',', '.') ?></td>
                        </tr>
                        <tr>
                            <td class="text-center">3</td>
                            <td>BHTN (1%)</td>
                            <td class="text-center">1%</td>
                            <td class="text-end text-danger"><?= number_format($bhtn, 0, ',', '.') ?></td>
                        </tr>
                        <?php $other_deduction = $stored_gross - $stored_net - $total_insurance; ?>
                        <?php if(abs($other_deduction) > 1000): ?>
                        <tr>
                            <td class="text-center">4</td>
                            <td>Thuế TNCN / Phạt
                                <?php if($discipline_list) echo "<br><small class='text-danger'>(" . implode(', ', $discipline_list) . ")</small>"; ?>
                            </td>
                            <td class="text-center">-</td>
                            <td class="text-end text-danger"><?= number_format($other_deduction, 0, ',', '.') ?></td>
                        </tr>
                        <?php endif; ?>

                        <tr class="total-net">
                            <td colspan="3" class="text-end">THỰC LĨNH:</td>
                            <td class="text-end"><?= number_format($stored_net, 0, ',', '.') ?></td>
                        </tr>
                    </tbody>
                </table>

                <div class="mb-4 fst-italic small text-muted">
                    * BHXH tính trên mức lương hợp đồng (Vùng I).
                </div>

                <div class="row signature-section text-center">
                    <div class="col-4">
                        <strong>Người lập biểu</strong><br>
                        <small>(Ký, họ tên)</small>
                        <span class="fake-signature">Duy Đạt</span>
                        <strong>Duy Đạt</strong>
                    </div>
                    <div class="col-4">
                        <strong>Giám đốc</strong><br>
                        <small>(Ký, đóng dấu)</small>
                        <span class="fake-signature">Gia Minh</span>
                        <strong>Gia Minh</strong>
                    </div>
                    <div class="col-4">
                        <strong>Người nhận</strong><br>
                        <small>(Ký, xác nhận)</small>
                        <div style="height: 60px;"></div>
                        <strong><?= htmlspecialchars($payroll['full_name']) ?></strong>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    document.getElementById('downloadBtn').addEventListener('click', function() {
        const element = document.getElementById('invoice-content');
        const opt = {
            margin: 0.3,
            filename: '<?= $filename ?>',
            image: {
                type: 'jpeg',
                quality: 0.98
            },
            html2canvas: {
                scale: 2,
                useCORS: true
            },
            jsPDF: {
                unit: 'in',
                format: 'a4',
                orientation: 'portrait'
            }
        };
        html2pdf().set(opt).from(element).save();
    });
    </script>

</body>

</html>