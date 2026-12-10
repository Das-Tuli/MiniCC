import java.util.*;

public class Main {
    static int counter = 0;
    interface Shape { double area(); }
    static class Circle implements Shape {
        private double r;
        Circle(double r) { this.r = r; }
        public double area() { return Math.PI * r * r; }
    }
    static int fib(int n) { return n < 2 ? n : fib(n - 1) + fib(n - 2); }
    public static void main(String[] args) {
        Scanner sc = new Scanner(System.in);
        int n = sc.nextInt();
        int[] arr = new int[n];
        List<Integer> list = new ArrayList<>();
        Map<String, List<Integer>> m = new HashMap<String, List<Integer>>();
        for (int i = 0; i < n; i++) { arr[i] = i * i; list.add(arr[i]); }
        for (int v : list) System.out.println(v);
        String s = "n=" + n;
        System.out.println(s + " fib=" + fib(n));
        Shape c = new Circle(2.0);
        System.out.printf("%.2f%n", c.area());
        long big = 1_000_000L;
        char ch = 'a';
        boolean ok = n > 3 && !(n == 5) || s.length() > 2;
        if (c instanceof Circle) { counter++; }
        try { int z = 1 / (n - n); } catch (ArithmeticException e) { System.out.println("div0"); } finally { counter--; }
        switch (n) { case 1: break; default: break; }
        outer:
        while (true) { break outer; }
    }
}
